<?php

/*
 * The boolean boundary against Laravel's real Config Repository.
 *
 * The standalone suite runs on a minimal config() stand-in. That stand-in used
 * `??`, which collapses a key that is present and holds null into "missing" —
 * and that masked a real defect: `SERVER_EXPIRY_AUTO_SUSPEND=null` in a .env
 * file (Laravel's environment parser maps `null` and `(null)` to PHP null)
 * was read as "not configured" and therefore resolved to the documented
 * default, true. A nonsense value would have enabled automatic suspensions.
 *
 * These tests use the real repository, so "the key is absent" and "the key is
 * there and holds null" cannot collapse: ConfigBoolean::fromConfig() passes a
 * sentinel default and treats a returned sentinel as absence.
 */

use Illuminate\Support\Facades\DB;
use SquadronStrike\ServerExpiry\Application\Contracts\ExpirationRepository;
use SquadronStrike\ServerExpiry\Support\ConfigBoolean;

beforeEach(function (): void {
    serverExpiryLifecycleBoot();
    serverExpiryLifecycleMigrate();
});

function serverExpiryRepository(): ExpirationRepository
{
    return app(ExpirationRepository::class);
}

it('keeps the documented default when the key is absent from the real config repository', function () {
    config()->set('server-expiry', ['warning_days_notice' => [7, 3, 1]]);

    expect(config()->has('server-expiry.auto_suspend_enabled'))->toBeFalse();
    expect(config('server-expiry.auto_suspend_enabled'))->toBeNull();

    expect(serverExpiryRepository()->isAutoSuspendEnabled())->toBeTrue();
});

it('treats an explicit null in the real config repository as malformed', function () {
    config()->set('server-expiry.auto_suspend_enabled', null);
    config()->set('server-expiry.notify_owner_on_suspend', null);

    expect(config()->has('server-expiry.auto_suspend_enabled'))->toBeTrue();
    expect(config('server-expiry.auto_suspend_enabled'))->toBeNull();

    expect(serverExpiryRepository()->isAutoSuspendEnabled())->toBeFalse();
    expect(serverExpiryRepository()->isNotifyOwnerOnSuspendEnabled())->toBeFalse();
});

it('distinguishes absent from explicit null on the real repository', function () {
    config()->set('server-expiry', ['warning_days_notice' => [7, 3, 1]]);
    expect(serverExpiryRepository()->isAutoSuspendEnabled())->toBeTrue();

    config()->set('server-expiry.auto_suspend_enabled', null);
    expect(serverExpiryRepository()->isAutoSuspendEnabled())->toBeFalse();

    config()->set('server-expiry.auto_suspend_enabled', 'yes');
    expect(serverExpiryRepository()->isAutoSuspendEnabled())->toBeTrue();

    config()->set('server-expiry.auto_suspend_enabled', '');
    expect(serverExpiryRepository()->isAutoSuspendEnabled())->toBeFalse();
});

it('normalizes every documented shape through the real config repository', function (mixed $value, bool $expected) {
    config()->set('server-expiry.auto_suspend_enabled', $value);

    expect(serverExpiryRepository()->isAutoSuspendEnabled())->toBe($expected);
    expect(ConfigBoolean::fromConfig('server-expiry.auto_suspend_enabled', true))->toBe($expected);
})->with([
    'native true' => [true, true],
    'native false' => [false, false],
    "'true'" => ['true', true],
    "'false'" => ['false', false],
    "'1'" => ['1', true],
    "'0'" => ['0', false],
    "'yes'" => ['yes', true],
    "'no'" => ['no', false],
    'explicit null' => [null, false],
    'blank' => ['', false],
    'malformed' => ['maybe', false],
]);

it('does not suspend when the real config holds an explicit null', function () {
    config()->set('server-expiry.auto_suspend_enabled', null);

    $server = serverExpiryExpiredServer(72);

    [$status] = serverExpiryRunLifecycleCommand();

    expect($status)->toBe(0);
    expect($server->fresh()->isSuspended())->toBeFalse();
    expect(DB::table('notification_idempotency')->where('server_id', (string) $server->id)->count())->toBe(0);
});
