<?php

declare(strict_types=1);

namespace SquadronStrike\ServerExpiry\Tests\Service;

use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SquadronStrike\ServerExpiry\Application\Contracts\ExpirationRepository;
use SquadronStrike\ServerExpiry\Application\Services\ExpirationService;
use SquadronStrike\ServerExpiry\Domain\Expiration\Enums\ExpirationStatus;
use SquadronStrike\ServerExpiry\Domain\Expiration\ValueObjects\ExpirationDate;
use SquadronStrike\ServerExpiry\Domain\Expiration\ValueObjects\GracePeriod;
use SquadronStrike\ServerExpiry\Domain\Expiration\ValueObjects\WarningThreshold;
use SquadronStrike\ServerExpiry\Infrastructure\Persistence\EloquentExpirationRepository;

use function clear_test_config;
use function set_test_config;

/**
 * Lifecycle behaviour under the real configuration boundary.
 *
 * The scheduled `pelican:process-server-expiration` command makes exactly two
 * configuration-dependent decisions:
 *
 *   1. `ExpirationService::isAutoSuspendEnabled()` — the master switch. When it
 *      is false the command returns before any warning or suspension work
 *      (documented in README: "Master switch for the whole lifecycle pass").
 *   2. `ExpirationService::processExpiration()` — per-server eligibility, which
 *      re-asks the master switch and the grace period.
 *
 * Both go through the REAL EloquentExpirationRepository (the object that threw
 * the production TypeError) over the plugin's config() harness; only row
 * persistence is in memory. That keeps the assertion about the actual boundary
 * the command calls instead of a stub that hardcodes a bool.
 */
final class AutoSuspendLifecycleGateTest extends TestCase
{
    private const SERVER_ID = 90210;

    private EloquentExpirationRepository $configBoundary;

    protected function setUp(): void
    {
        parent::setUp();

        clear_test_config();
        $this->configBoundary = new EloquentExpirationRepository;
    }

    protected function tearDown(): void
    {
        clear_test_config();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function enabledValues(): array
    {
        return [
            'native true' => [true],
            "'true'" => ['true'],
            "'1'" => ['1'],
            "'yes'" => ['yes'],
        ];
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function disabledValues(): array
    {
        return [
            'native false' => [false],
            "'false'" => ['false'],
            "'0'" => ['0'],
            "'no'" => ['no'],
            'blank (what Pelican writes for a saved off toggle)' => [''],
        ];
    }

    #[DataProvider('enabledValues')]
    public function test_enabled_auto_suspend_allows_the_lifecycle_to_suspend(mixed $value): void
    {
        set_test_config(['server-expiry.auto_suspend_enabled' => $value]);

        $service = $this->service(expiredHoursAgo: 72);

        self::assertTrue($service->isAutoSuspendEnabled(), 'The master switch must read as enabled');
        self::assertTrue(
            $service->processExpiration(self::SERVER_ID),
            'An expired server must stay eligible for suspension while auto-suspend is enabled'
        );
    }

    #[DataProvider('disabledValues')]
    public function test_disabled_auto_suspend_prevents_processing(mixed $value): void
    {
        set_test_config(['server-expiry.auto_suspend_enabled' => $value]);

        $service = $this->service(expiredHoursAgo: 72);

        self::assertFalse($service->isAutoSuspendEnabled(), 'The master switch must read as disabled');
        self::assertFalse(
            $service->processExpiration(self::SERVER_ID),
            'With auto-suspend disabled the lifecycle must never suspend'
        );
    }

    /**
     * An invalid value must not abort the run and must not suspend: the safe
     * fallback is "disabled", so a typo in .env cannot start suspending servers.
     */
    public function test_malformed_auto_suspend_configuration_is_not_fatal_and_does_not_suspend(): void
    {
        set_test_config(['server-expiry.auto_suspend_enabled' => 'ture']);

        $service = $this->service(expiredHoursAgo: 72);

        self::assertFalse($service->isAutoSuspendEnabled());
        self::assertFalse($service->processExpiration(self::SERVER_ID));
    }

    /**
     * The documented grace-period default is 0, and 0 means "no additional
     * grace", not "disabled": an expired server is still suspended.
     */
    public function test_default_zero_grace_period_does_not_disable_suspension(): void
    {
        set_test_config(['server-expiry.auto_suspend_enabled' => 'true']);

        $service = $this->service(expiredHoursAgo: 1);

        self::assertSame(0, $service->getRepository()->getGracePeriod()->hours());
        self::assertTrue($service->processExpiration(self::SERVER_ID));
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function graceValues(): array
    {
        return [
            'integer zero' => [0, 0],
            'string zero' => ['0', 0],
            'blank' => ['', 0],
            'positive integer' => [48, 48],
            'positive numeric string' => ['48', 48],
            'negative value clamps to zero' => [-5, 0],
            'malformed falls back to zero' => ['abc', 0],
        ];
    }

    #[DataProvider('graceValues')]
    public function test_grace_period_normalization_is_unchanged(mixed $value, int $expectedHours): void
    {
        set_test_config(['server-expiry.grace_period_hours' => $value]);

        $grace = $this->configBoundary->getGracePeriod();

        self::assertInstanceOf(GracePeriod::class, $grace);
        self::assertSame($expectedHours, $grace->hours());
    }

    /**
     * A positive grace period still defers the suspension, and the deferral ends
     * when the grace window closes — the existing lifecycle behaviour.
     */
    public function test_positive_grace_period_still_defers_then_allows_suspension(): void
    {
        set_test_config([
            'server-expiry.auto_suspend_enabled' => 'true',
            'server-expiry.grace_period_hours' => '48',
        ]);

        $insideGrace = $this->service(expiredHoursAgo: 5);
        self::assertFalse(
            $insideGrace->processExpiration(self::SERVER_ID),
            'A server inside its grace period must not be suspended'
        );
        self::assertSame(ExpirationStatus::GRACE, $insideGrace->getStatus(self::SERVER_ID));

        $pastGrace = $this->service(expiredHoursAgo: 72);
        self::assertTrue(
            $pastGrace->processExpiration(self::SERVER_ID),
            'Once the grace window has elapsed the server must be eligible again'
        );
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function notifyValues(): array
    {
        return [
            'native true' => [true, true],
            "'true'" => ['true', true],
            "'1'" => ['1', true],
            "'yes'" => ['yes', true],
            'native false' => [false, false],
            "'false'" => ['false', false],
            "'0'" => ['0', false],
            "'no'" => ['no', false],
            'blank' => ['', false],
            'malformed' => ['sometimes', false],
        ];
    }

    #[DataProvider('notifyValues')]
    public function test_owner_notification_setting_behaves_for_both_states(mixed $value, bool $expected): void
    {
        set_test_config(['server-expiry.notify_owner_on_suspend' => $value]);

        $service = $this->service(expiredHoursAgo: 72);

        self::assertSame($expected, $service->isNotifyOwnerOnSuspendEnabled());
    }

    /**
     * Notification configuration is independent of the suspension gate: turning
     * owner mail off must not stop a suspension from being decided.
     */
    public function test_notification_setting_does_not_change_the_suspension_decision(): void
    {
        set_test_config([
            'server-expiry.auto_suspend_enabled' => 'true',
            'server-expiry.notify_owner_on_suspend' => 'no',
        ]);

        $service = $this->service(expiredHoursAgo: 72);

        self::assertFalse($service->isNotifyOwnerOnSuspendEnabled());
        self::assertTrue($service->processExpiration(self::SERVER_ID));
    }

    /**
     * Warning thresholds still come out of the same normalization they had
     * before the boolean fix (ascending, deduplicated, positive only).
     */
    public function test_warning_threshold_behaviour_is_unchanged(): void
    {
        set_test_config(['server-expiry.warning_days_notice' => '7,3,1']);

        $days = array_map(
            static fn (WarningThreshold $threshold): int => $threshold->days(),
            $this->configBoundary->getWarningThresholds()
        );

        self::assertSame([1, 3, 7], $days);
    }

    /**
     * A repository whose configuration questions are answered by the REAL
     * Eloquent implementation and whose row storage is in memory.
     */
    private function service(
        ?int $expiredHoursAgo = null,
        ?int $expiringInHours = null,
        bool $permanent = false,
    ): ExpirationService {
        $expiration = match (true) {
            $permanent => ExpirationDate::permanent(),
            $expiredHoursAgo !== null => ExpirationDate::fromDateTime(
                (new DateTimeImmutable('now'))->modify('-'.$expiredHoursAgo.' hours')
            ),
            default => ExpirationDate::fromDateTime(
                (new DateTimeImmutable('now'))->modify('+'.($expiringInHours ?? 24).' hours')
            ),
        };

        return new ExpirationService(new class($expiration, $this->configBoundary) implements ExpirationRepository
        {
            public function __construct(
                private readonly ExpirationDate $expiration,
                private readonly EloquentExpirationRepository $configBoundary,
            ) {}

            public function getExpiration(int|string $serverId): ExpirationDate
            {
                return $this->expiration;
            }

            public function setExpiration(int|string $serverId, ExpirationDate $expirationDate): void
            {
                throw new LogicException('persistence is out of scope for this test');
            }

            public function clearExpiration(int|string $serverId): void
            {
                throw new LogicException('persistence is out of scope for this test');
            }

            public function getGracePeriod(): GracePeriod
            {
                return $this->configBoundary->getGracePeriod();
            }

            public function getWarningThresholds(): array
            {
                return $this->configBoundary->getWarningThresholds();
            }

            public function isAutoSuspendEnabled(): bool
            {
                return $this->configBoundary->isAutoSuspendEnabled();
            }

            public function isNotifyOwnerOnSuspendEnabled(): bool
            {
                return $this->configBoundary->isNotifyOwnerOnSuspendEnabled();
            }
        });
    }
}
