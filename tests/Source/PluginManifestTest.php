<?php

declare(strict_types=1);

namespace SquadronStrike\ServerExpiry\Tests\Source;

use JsonException;
use PHPUnit\Framework\TestCase;

/**
 * plugin.json is the manifest the panel reads to install, load and update the
 * plugin. Two properties are pinned here because both have broken in the wild:
 *
 *  - `api_version` was absent, so the panel's Plugins table showed
 *    "plugin.json does not declare an api_version, assuming 1"
 *    (PluginResource renders `admin/plugin.api_version_missing` whenever the
 *    model's `api_version` is null; Plugin::effectiveApiVersion() then falls
 *    back to 1).
 *  - `update_url` pointed at the retired Hub host `hub.pelican.dev`, while the
 *    canonical domain is `pelican.dev` (the panel's own default is
 *    `PANEL_PLUGIN_HUB_URL=https://pelican.dev`).
 *
 * Everything else in the manifest is asserted unchanged: the id, namespace,
 * class, panels, panel_version and providers are the installation contract.
 */
final class PluginManifestTest extends TestCase
{
    private const MANIFEST = __DIR__.'/../../plugin.json';

    private const EXPECTED_UPDATE_URL = 'https://pelican.dev/plugins/server-expiry/update.json';

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $raw = (string) file_get_contents(self::MANIFEST);

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::fail('plugin.json is not valid JSON: '.$exception->getMessage());
        }

        self::assertIsArray($decoded);

        return $decoded;
    }

    public function test_manifest_is_valid_json(): void
    {
        // json_decode with JSON_THROW_ON_ERROR inside manifest() is the assertion;
        // reaching here means the file parses.
        self::assertNotEmpty($this->manifest());
    }

    public function test_manifest_declares_api_version_as_integer_one(): void
    {
        $manifest = $this->manifest();

        self::assertArrayHasKey('api_version', $manifest, 'plugin.json must declare api_version to silence the panel warning');
        self::assertSame(1, $manifest['api_version'], 'api_version must be the integer 1, not the string "1"');
    }

    /**
     * The raw JSON text is checked as well: a quoted "1" decodes to a string and
     * would be a different manifest than the one the panel expects.
     */
    public function test_api_version_is_not_a_quoted_string_in_the_raw_manifest(): void
    {
        $raw = (string) file_get_contents(self::MANIFEST);

        self::assertMatchesRegularExpression('/"api_version"\s*:\s*1\s*[,}]/', $raw);
        self::assertDoesNotMatchRegularExpression('/"api_version"\s*:\s*"/', $raw);
    }

    public function test_update_url_points_at_the_canonical_pelican_domain(): void
    {
        self::assertSame(self::EXPECTED_UPDATE_URL, $this->manifest()['update_url'] ?? null);
    }

    public function test_manifest_no_longer_references_the_retired_hub_host(): void
    {
        $raw = (string) file_get_contents(self::MANIFEST);

        self::assertStringNotContainsString('hub.pelican.dev', $raw);
    }

    /**
     * The properties that make the plugin installable must survive the manifest
     * edit untouched.
     */
    public function test_existing_manifest_properties_are_preserved(): void
    {
        $manifest = $this->manifest();

        self::assertSame('server-expiry', $manifest['id'] ?? null);
        self::assertSame('Server Expiry & Auto-Suspend', $manifest['name'] ?? null);
        self::assertSame('Abdulrahman Othman', $manifest['author'] ?? null);
        // The version is a release fact, not a fixture: it must be a semver
        // string and the CHANGELOG must carry a matching section, so a version
        // bump cannot leave the manifest and the changelog out of step (or fail
        // this test for doing its job).
        $version = $manifest['version'] ?? null;
        self::assertIsString($version);
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version);
        self::assertStringContainsString(
            '## ['.$version.']',
            (string) file_get_contents(__DIR__.'/../../CHANGELOG.md'),
            'plugin.json version must have a matching CHANGELOG section'
        );
        self::assertSame('plugin', $manifest['category'] ?? null);
        self::assertSame('https://github.com/3bdulrahmanOthman/server-expiry', $manifest['url'] ?? null);
        self::assertSame('SquadronStrike\\ServerExpiry', $manifest['namespace'] ?? null);
        self::assertSame('ServerExpiryPlugin', $manifest['class'] ?? null);
        self::assertSame(['admin', 'server'], $manifest['panels'] ?? null);
        self::assertSame('^1.0.0-beta38', $manifest['panel_version'] ?? null);
        self::assertArrayHasKey('composer_packages', $manifest);
        self::assertNull($manifest['composer_packages']);
        self::assertSame([
            'SquadronStrike\\ServerExpiry\\Providers\\ExpirationServiceProvider',
            'SquadronStrike\\ServerExpiry\\Providers\\WebhookServiceProvider',
            'SquadronStrike\\ServerExpiry\\Providers\\ExpirationApiRouteServiceProvider',
        ], $manifest['providers'] ?? null);
    }

    /**
     * The manifest's class and providers must resolve to real files, so the
     * manifest cannot drift away from the code it points at.
     */
    public function test_manifest_entry_points_exist_in_the_tree(): void
    {
        $manifest = $this->manifest();

        self::assertFileExists(__DIR__.'/../../src/ServerExpiryPlugin.php');

        foreach ($manifest['providers'] as $provider) {
            $relative = str_replace('SquadronStrike\\ServerExpiry\\', '', $provider);
            $path = __DIR__.'/../../src/'.str_replace('\\', '/', $relative).'.php';

            self::assertFileExists($path, "Manifest provider {$provider} has no source file");
        }
    }
}
