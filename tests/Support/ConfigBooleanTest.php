<?php

declare(strict_types=1);

namespace SquadronStrike\ServerExpiry\Tests\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SquadronStrike\ServerExpiry\Support\ConfigBoolean;

use function clear_test_config;
use function set_test_config;

/**
 * Unit matrix for the shared boolean configuration normalizer.
 *
 * Every boolean setting in the plugin resolves through this one class, so the
 * cases here are the product contract for all of them: native booleans are
 * preserved, the documented spellings are understood, an absent key keeps the
 * documented default, and anything else resolves to false (the explicit safe
 * fallback) instead of throwing or — worse — casting to true.
 */
final class ConfigBooleanTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        clear_test_config();
    }

    protected function tearDown(): void
    {
        clear_test_config();
        parent::tearDown();
    }

    /**
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function recognizedValues(): array
    {
        return [
            'native true' => [true, true],
            'native false' => [false, false],
            'string true' => ['true', true],
            'string false' => ['false', false],
            'string 1' => ['1', true],
            'string 0' => ['0', false],
            'string yes' => ['yes', true],
            'string no' => ['no', false],
            'uppercase TRUE' => ['TRUE', true],
            'uppercase FALSE' => ['FALSE', false],
            'mixed case Yes' => ['Yes', true],
            'mixed case nO' => ['nO', false],
            'padded string' => ['  true  ', true],
            'integer 1' => [1, true],
            'integer 0' => [0, false],
            'float 1.0' => [1.0, true],
            'float 0.0' => [0.0, false],
        ];
    }

    #[DataProvider('recognizedValues')]
    public function test_recognized_values_normalize_to_the_expected_boolean(mixed $value, bool $expected): void
    {
        self::assertSame($expected, ConfigBoolean::normalize($value, ! $expected));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformedValues(): array
    {
        return [
            'blank string (Pelican writes KEY= for a saved false)' => [''],
            'whitespace only' => ['   '],
            'unrecognized word' => ['maybe'],
            'numeric but not boolean' => ['2'],
            'negative integer' => [-1],
            'other integer' => [2],
            'other float' => [0.5],
            'array' => [['true']],
            'object' => [new \stdClass],
            'y/n shorthand is not in the contract' => ['y'],
            'on/off is not in the contract' => ['on'],
        ];
    }

    /**
     * The explicit safe fallback: an unusable value must never resolve to true,
     * whatever default the setting documents.
     */
    #[DataProvider('malformedValues')]
    public function test_malformed_values_resolve_to_false_even_when_the_default_is_true(mixed $value): void
    {
        self::assertFalse(ConfigBoolean::normalize($value, true));
        self::assertFalse(ConfigBoolean::normalize($value, false));
    }

    /**
     * The documented default applies only to an absent key, and it is applied in
     * both directions (a setting documented as false stays false when absent).
     */
    public function test_absent_value_keeps_the_documented_default(): void
    {
        self::assertTrue(ConfigBoolean::normalize(null, true));
        self::assertFalse(ConfigBoolean::normalize(null, false));
    }

    public function test_malformed_values_never_raise_a_type_error(): void
    {
        foreach ([null, '', 'abc', [], new \stdClass, -1, 2, 0.5, NAN, INF, STDOUT] as $value) {
            // The assertion is that the call returns at all; a TypeError from a
            // strict `: bool` return would surface here as an error, not a pass.
            $result = ConfigBoolean::normalize($value, true);

            self::assertIsBool($result);
        }
    }

    public function test_from_config_reads_and_normalizes_the_configured_value(): void
    {
        set_test_config(['server-expiry.auto_suspend_enabled' => 'no']);
        self::assertFalse(ConfigBoolean::fromConfig('server-expiry.auto_suspend_enabled', true));

        set_test_config(['server-expiry.auto_suspend_enabled' => '1']);
        self::assertTrue(ConfigBoolean::fromConfig('server-expiry.auto_suspend_enabled', true));
    }

    public function test_from_config_falls_back_to_the_documented_default_when_the_key_is_absent(): void
    {
        self::assertTrue(ConfigBoolean::fromConfig('server-expiry.auto_suspend_enabled', true));
        self::assertFalse(ConfigBoolean::fromConfig('server-expiry.notify_owner_on_suspend', false));
    }

    /**
     * A key explicitly set to null (config('…') returns null rather than the
     * default) is "absent", not malformed.
     */
    public function test_null_config_value_uses_the_default_not_the_safe_fallback(): void
    {
        set_test_config(['server-expiry.auto_suspend_enabled' => null]);

        self::assertTrue(ConfigBoolean::fromConfig('server-expiry.auto_suspend_enabled', true));
    }
}
