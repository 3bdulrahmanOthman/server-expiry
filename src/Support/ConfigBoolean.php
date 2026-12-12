<?php

declare(strict_types=1);

namespace SquadronStrike\ServerExpiry\Support;

/**
 * Normalization boundary for boolean configuration values.
 *
 * A `.env`-backed setting does not arrive as a PHP boolean. Laravel's `env()`
 * only converts the literal words `true` and `false`; everything else a panel
 * can write reaches `config()` as a string:
 *
 *   SERVER_EXPIRY_AUTO_SUSPEND=1     -> '1'
 *   SERVER_EXPIRY_AUTO_SUSPEND=yes   -> 'yes'
 *   SERVER_EXPIRY_AUTO_SUSPEND=      -> ''   (what Pelican's Env writer emits
 *                                            for a bool false: `$key.'='.$value`)
 *
 * Returning such a value from a method declared `: bool` is a TypeError under
 * `declare(strict_types=1)` — the production failure this class exists to
 * prevent. A naive `(bool)` cast is not a fix either: `(bool) 'false'` is true
 * in PHP, so an operator who disabled auto-suspension would have had it
 * silently re-enabled.
 *
 * Policy, applied identically to every boolean setting:
 *
 *  - native booleans pass through untouched;
 *  - the recognized spellings are true/false, 1/0 and yes/no (case-insensitive,
 *    surrounding whitespace ignored), plus the integers 1 and 0 and the floats
 *    1.0 and 0.0;
 *  - a missing key (`null`, or a `config()` call that fell through to its
 *    default) keeps the documented default;
 *  - anything else — blank, 'maybe', 2, an array — is malformed and resolves to
 *    FALSE. That is the explicit safe fallback: an unparseable auto-suspend
 *    value must never enable automatic suspensions, and an unparseable notify
 *    value must never send mail the operator did not ask for.
 *
 * A blank value is deliberately treated as malformed rather than as "unset":
 * Pelican's `Env::writeVariables()` writes a PHP `false` as `KEY=` (an empty
 * value), so blank is exactly what the plugin's own settings toggle produces
 * when it is switched off. Treating it as the documented default would turn a
 * saved "off" back into "on".
 */
final class ConfigBoolean
{
    /**
     * Sentinel passed to config() so an absent key is distinguishable from a key
     * that is present and holds null. A config value can never be this object.
     */
    private static ?object $missing = null;

    /**
     * Spellings that mean true.
     *
     * @var list<string>
     */
    private const TRUTHY = ['true', '1', 'yes'];

    /**
     * Spellings that mean false.
     *
     * @var list<string>
     */
    private const FALSY = ['false', '0', 'no'];

    /**
     * Normalize a raw configuration value to a boolean.
     *
     * @param  mixed  $value  The raw value read from config (any type).
     * @param  bool  $default  The documented default, used only when the key is absent.
     */
    public static function normalize(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        // Explicit null is malformed, not absent: see the class docblock.
        if ($value === null) {
            return false;
        }

        if (is_int($value)) {
            return match ($value) {
                1 => true,
                0 => false,
                default => false, // not a boolean representation -> fail safe
            };
        }

        if (is_float($value)) {
            return match (true) {
                $value === 1.0 => true,
                $value === 0.0 => false,
                default => false,
            };
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            if (in_array($normalized, self::TRUTHY, true)) {
                return true;
            }

            if (in_array($normalized, self::FALSY, true)) {
                return false;
            }

            return false; // blank or unrecognized -> fail safe
        }

        // Arrays, objects, resources: never a boolean, never an exception.
        return false;
    }

    /**
     * Read a boolean setting from configuration, normalized.
     *
     * @param  string  $key  The configuration key, e.g. 'server-expiry.auto_suspend_enabled'.
     * @param  bool  $default  The documented default for the setting.
     */
    public static function fromConfig(string $key, bool $default): bool
    {
        $value = config($key, self::missing());

        if ($value === self::missing()) {
            return $default;
        }

        return self::normalize($value, $default);
    }

    /**
     * The sentinel used to detect an absent configuration key.
     */
    private static function missing(): object
    {
        return self::$missing ??= new \stdClass;
    }
}
