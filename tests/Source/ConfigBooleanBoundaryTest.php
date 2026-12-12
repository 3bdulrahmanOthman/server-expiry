<?php

declare(strict_types=1);

namespace SquadronStrike\ServerExpiry\Tests\Source;

use PHPUnit\Framework\TestCase;

/**
 * Guards the boolean configuration boundary at the source level.
 *
 * The behavioural suites (BooleanConfigBoundaryTest, ConfigBooleanTest,
 * AutoSuspendLifecycleGateTest) prove the current implementation is correct.
 * This suite exists so the defect cannot be reintroduced by a later edit in a
 * place the behavioural suites do not reach — a new boolean setting, or a
 * `(bool)` cast on a config value somewhere else in the plugin.
 *
 * Both patterns it forbids are real:
 *  - `return config(...)` from a method declared `: bool` threw the production
 *    TypeError, because .env values arrive as strings;
 *  - `(bool) config(...)` is not a fix: `(bool) 'false'` is true in PHP, which
 *    would silently re-enable auto-suspension for an operator who turned it off.
 */
final class ConfigBooleanBoundaryTest extends TestCase
{
    private const SOURCE_ROOT = __DIR__.'/../../src';

    /**
     * Every PHP file under src/.
     *
     * @return array<string, string> path => contents
     */
    private function sources(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::SOURCE_ROOT, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }

        self::assertNotEmpty($files, 'The plugin source tree must not be empty');

        return $files;
    }

    public function test_no_source_file_casts_a_config_value_to_boolean(): void
    {
        foreach ($this->sources() as $path => $source) {
            self::assertDoesNotMatchRegularExpression(
                '/\(\s*bool\s*\)\s*config\s*\(/',
                $source,
                basename($path).' must normalize configuration through ConfigBoolean, never a (bool) cast'
            );
        }
    }

    public function test_no_bool_returning_method_returns_raw_config(): void
    {
        foreach ($this->sources() as $path => $source) {
            self::assertDoesNotMatchRegularExpression(
                '/function\s+\w+\s*\([^)]*\)\s*:\s*bool\s*\{[^}]*return\s+config\s*\(/s',
                $source,
                basename($path).' must not return a raw config() value from a strict bool method'
            );
        }
    }

    public function test_both_repository_boolean_settings_use_the_shared_boundary(): void
    {
        $repository = (string) file_get_contents(
            self::SOURCE_ROOT.'/Infrastructure/Persistence/EloquentExpirationRepository.php'
        );

        self::assertStringContainsString(
            "ConfigBoolean::fromConfig('server-expiry.auto_suspend_enabled', true)",
            $repository
        );
        self::assertStringContainsString(
            "ConfigBoolean::fromConfig('server-expiry.notify_owner_on_suspend', true)",
            $repository
        );
    }

    /**
     * The parsing rule lives in exactly one place: the repository and the view
     * model must not each grow their own copy of it.
     */
    public function test_boolean_parsing_is_not_duplicated_outside_the_boundary(): void
    {
        foreach ($this->sources() as $path => $source) {
            if (str_ends_with($path, '/Support/ConfigBoolean.php')) {
                continue;
            }

            self::assertDoesNotMatchRegularExpression(
                "/in_array\([^)]*\\['true'/",
                $source,
                basename($path).' must not re-implement boolean string parsing'
            );
        }
    }
}
