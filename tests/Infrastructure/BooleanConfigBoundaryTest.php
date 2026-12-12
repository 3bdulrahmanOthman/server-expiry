<?php

declare(strict_types=1);

namespace SquadronStrike\ServerExpiry\Tests\Infrastructure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SquadronStrike\ServerExpiry\Infrastructure\Persistence\EloquentExpirationRepository;
use SquadronStrike\ServerExpiry\Support\ConfigBoolean;

use function clear_test_config;
use function set_test_config;

/**
 * Regression guard for the production P0 TypeError:
 *
 *   EloquentExpirationRepository::isAutoSuspendEnabled(): Return value must be
 *   of type bool, string returned.
 *
 * Both boolean settings declare a strict `: bool` return and used to return
 * `config(...)` directly, while `config/server-expiry.php` reads them through
 * `env()` — which only converts the literal words `true`/`false`. Any other
 * shape a panel writes (`=1`, `=yes`, or `=` for a saved toggle that is off)
 * reached the return statement as a string and aborted the scheduled
 * `pelican:process-server-expiration` command under strict_types.
 *
 * These cases run against the REAL repository implementation over the plugin's
 * existing config() harness, so they exercise the boundary the command calls
 * rather than a stub.
 */
final class BooleanConfigBoundaryTest extends TestCase
{
    private const AUTO_SUSPEND = 'server-expiry.auto_suspend_enabled';

    private const NOTIFY = 'server-expiry.notify_owner_on_suspend';

    private EloquentExpirationRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        clear_test_config();
        $this->repository = new EloquentExpirationRepository;
    }

    protected function tearDown(): void
    {
        clear_test_config();
        parent::tearDown();
    }

    /**
     * The full required matrix, run against both settings.
     *
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function booleanMatrix(): array
    {
        return [
            'true enabled' => [true, true],
            'false disabled' => [false, false],
            "'true' enabled" => ['true', true],
            "'false' disabled" => ['false', false],
            "'1' enabled" => ['1', true],
            "'0' disabled" => ['0', false],
            "'yes' enabled" => ['yes', true],
            "'no' disabled" => ['no', false],
        ];
    }

    #[DataProvider('booleanMatrix')]
    public function test_auto_suspend_setting_returns_a_real_boolean(mixed $value, bool $expected): void
    {
        set_test_config([self::AUTO_SUSPEND => $value]);

        $result = $this->repository->isAutoSuspendEnabled();

        self::assertIsBool($result);
        self::assertSame($expected, $result);
    }

    #[DataProvider('booleanMatrix')]
    public function test_notify_owner_setting_returns_a_real_boolean(mixed $value, bool $expected): void
    {
        set_test_config([self::NOTIFY => $value]);

        $result = $this->repository->isNotifyOwnerOnSuspendEnabled();

        self::assertIsBool($result);
        self::assertSame($expected, $result);
    }

    /**
     * Missing configuration keeps the documented default (`true`) for both
     * settings — the behaviour before the fix, preserved.
     */
    public function test_missing_configuration_keeps_the_documented_defaults(): void
    {
        self::assertTrue($this->repository->isAutoSuspendEnabled());
        self::assertTrue($this->repository->isNotifyOwnerOnSuspendEnabled());
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformedValues(): array
    {
        return [
            'unrecognized word' => ['maybe'],
            'blank (what Pelican writes for a saved off toggle)' => [''],
            'whitespace' => ['  '],
            'out-of-range integer' => [2],
            'negative integer' => [-1],
            'array' => [[true]],
            'object' => [new \stdClass],
            'explicit null (env `null` / `(null)`)' => [null],
        ];
    }

    /**
     * An invalid value resolves to the explicit safe fallback (false) for both
     * settings: a bad .env entry must never enable automatic suspensions or
     * unsolicited owner mail, and it must never raise a TypeError.
     */
    #[DataProvider('malformedValues')]
    public function test_invalid_configuration_uses_the_safe_fallback(mixed $value): void
    {
        set_test_config([self::AUTO_SUSPEND => $value, self::NOTIFY => $value]);

        self::assertFalse($this->repository->isAutoSuspendEnabled());
        self::assertFalse($this->repository->isNotifyOwnerOnSuspendEnabled());
    }

    /**
     * An explicit null is malformed configuration, not a missing key: Laravel's
     * environment parser maps `.env` `null`/`(null)` to PHP null, and
     * SERVER_EXPIRY_AUTO_SUSPEND defaults to true, so treating null as "not
     * configured" would enable automatic suspensions on a nonsense value.
     */
    public function test_explicit_null_configuration_uses_the_safe_fallback(): void
    {
        set_test_config([self::AUTO_SUSPEND => null, self::NOTIFY => null]);

        self::assertFalse($this->repository->isAutoSuspendEnabled());
        self::assertFalse($this->repository->isNotifyOwnerOnSuspendEnabled());
    }

    /**
     * A genuinely missing key still keeps the documented default for both
     * settings, which is what the empty harness store represents.
     */
    public function test_absent_configuration_keeps_the_documented_default(): void
    {
        clear_test_config();

        self::assertTrue($this->repository->isAutoSuspendEnabled());
        self::assertTrue($this->repository->isNotifyOwnerOnSuspendEnabled());
    }

    /**
     * Unexpected types must not throw. A TypeError out of this method is the
     * exact production failure, so it is asserted away explicitly.
     */
    public function test_unexpected_types_do_not_raise_a_type_error(): void
    {
        $unexpected = [[], new \stdClass, 1.5, 'abc', ''];

        foreach ($unexpected as $value) {
            set_test_config([self::AUTO_SUSPEND => $value, self::NOTIFY => $value]);

            self::assertIsBool($this->repository->isAutoSuspendEnabled());
            self::assertIsBool($this->repository->isNotifyOwnerOnSuspendEnabled());
        }
    }

    /**
     * Native booleans are preserved untouched — the programmatic config path
     * behaves exactly as it did before the fix.
     */
    public function test_native_booleans_pass_through_unchanged(): void
    {
        set_test_config([self::AUTO_SUSPEND => false, self::NOTIFY => false]);
        self::assertFalse($this->repository->isAutoSuspendEnabled());
        self::assertFalse($this->repository->isNotifyOwnerOnSuspendEnabled());

        set_test_config([self::AUTO_SUSPEND => true, self::NOTIFY => true]);
        self::assertTrue($this->repository->isAutoSuspendEnabled());
        self::assertTrue($this->repository->isNotifyOwnerOnSuspendEnabled());
    }

    /**
     * Both settings share one parsing rule: whatever the repository answers for
     * the same raw value must equal the shared normalizer's answer, so the two
     * settings can never drift apart.
     */
    public function test_both_settings_share_the_same_normalization_rule(): void
    {
        foreach (['true', 'false', '1', '0', 'yes', 'no', '', 'maybe', 2, null, true, false] as $value) {
            set_test_config([self::AUTO_SUSPEND => $value, self::NOTIFY => $value]);

            self::assertSame(
                ConfigBoolean::normalize($value, true),
                $this->repository->isAutoSuspendEnabled(),
                'isAutoSuspendEnabled() must follow the shared normalization rule'
            );
            self::assertSame(
                ConfigBoolean::normalize($value, true),
                $this->repository->isNotifyOwnerOnSuspendEnabled(),
                'isNotifyOwnerOnSuspendEnabled() must follow the shared normalization rule'
            );
        }
    }
}
