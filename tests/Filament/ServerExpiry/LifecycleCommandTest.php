<?php

/*
 * Lifecycle command behaviour under real configuration.
 *
 * `pelican:process-server-expiration` is the scheduled entry point that turns
 * expiration data into warnings and suspensions. Its two configuration
 * decisions — the SERVER_EXPIRY_AUTO_SUSPEND master switch and
 * SERVER_EXPIRY_NOTIFY_ON_SUSPEND — used to be read straight out of config()
 * by a strict `: bool` method, which threw
 *
 *   TypeError: ... isAutoSuspendEnabled(): Return value must be of type bool,
 *   string returned
 *
 * the moment a .env value existed. These tests run the REAL command class,
 * with the REAL service and repository, against the REAL panel database, so
 * the assertion is about what the scheduler actually does rather than about
 * the shape of the source.
 *
 * The lifecycle command is auto-discovered by Pelican's PluginService, which
 * returns early under runningUnitTests(); the command is therefore instantiated
 * and run through its normal Symfony lifecycle here, exactly as the console
 * kernel would.
 */

use App\Models\Server;
use App\Services\Servers\SuspensionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use SquadronStrike\ServerExpiry\Application\Services\ExpirationService;
use SquadronStrike\ServerExpiry\Console\Commands\ProcessServerExpirationCommand;
use SquadronStrike\ServerExpiry\Domain\Events\ExpirationSet;
use SquadronStrike\ServerExpiry\Domain\Events\ServerRenewed;
use SquadronStrike\ServerExpiry\Domain\Expiration\ValueObjects\ExpirationDate;
use SquadronStrike\ServerExpiry\Listeners\ExpirationSetListener;
use SquadronStrike\ServerExpiry\Listeners\ServerRenewedListener;
use SquadronStrike\ServerExpiry\Notifications\ServerExpiredNotification;
use SquadronStrike\ServerExpiry\Notifications\ServerExpiringWarningNotification;
use SquadronStrike\ServerExpiry\Providers\ExpirationApiRouteServiceProvider;
use SquadronStrike\ServerExpiry\Providers\ExpirationServiceProvider;
use SquadronStrike\ServerExpiry\Providers\ServerExpiryServiceProvider;
use SquadronStrike\ServerExpiry\Providers\WebhookServiceProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

if (! function_exists('serverExpiryLifecycleBoot')) {
    /**
     * Boot the plugin the way the rest of the Filament suite does.
     *
     * Reuses the shared helper when the sibling suite defined it; otherwise
     * performs the same registration, so this file also runs on its own.
     */
    function serverExpiryLifecycleBoot(): void
    {
        if (function_exists('serverExpiryBootPlugin')) {
            serverExpiryBootPlugin();

            return;
        }

        $classLoader = require base_path('vendor/autoload.php');
        $namespace = 'SquadronStrike\\ServerExpiry\\';

        if (! array_key_exists($namespace, $classLoader->getPrefixesPsr4())) {
            $classLoader->setPsr4($namespace, plugin_path('server-expiry', 'src/'));
        }

        config()->set('server-expiry', require plugin_path('server-expiry', 'config/server-expiry.php'));

        foreach ([
            ExpirationServiceProvider::class,
            WebhookServiceProvider::class,
            ExpirationApiRouteServiceProvider::class,
            ServerExpiryServiceProvider::class,
        ] as $provider) {
            app()->register($provider);
        }
    }
}

if (! function_exists('serverExpiryLifecycleMigrate')) {
    function serverExpiryLifecycleMigrate(): void
    {
        if (function_exists('serverExpiryMigrate')) {
            serverExpiryMigrate();

            return;
        }

        $migrator = app('migrator');

        if (! $migrator->repositoryExists()) {
            $migrator->getRepository()->createRepository();
        }

        $migrator->run(plugin_path('server-expiry', 'database/migrations'));
    }
}

if (! function_exists('serverExpiryRunLifecycleCommand')) {
    /**
     * Run the real lifecycle command through Symfony's command lifecycle.
     *
     * @return array{0: int, 1: string} exit code and console output
     */
    function serverExpiryRunLifecycleCommand(): array
    {
        $command = new ProcessServerExpirationCommand(
            app(SuspensionService::class),
            app(ExpirationService::class),
        );

        $command->setLaravel(app());

        $input = new ArrayInput([], $command->getDefinition());
        $output = new BufferedOutput;

        $status = $command->run($input, $output);

        return [$status, $output->fetch()];
    }
}

if (! function_exists('serverExpiryExpiredServer')) {
    /**
     * A server whose expiration is $hoursAgo hours in the past.
     */
    function serverExpiryExpiredServer(int $hoursAgo): Server
    {
        $server = createServerModel();

        // Point the node at a closed local port: the suspension write happens
        // before the daemon sync, and the command handles the failed sync — the
        // same divergence a production panel with wings unreachable produces.
        DB::table('nodes')->where('id', $server->node_id)->update(['fqdn' => '127.0.0.1', 'daemon_listen' => 1]);

        DB::table('servers')->where('id', $server->id)->update([
            'expires_at' => now()->subHours($hoursAgo),
            'status' => null,
        ]);

        return $server->refresh();
    }
}

if (! function_exists('serverExpiryExpiringServer')) {
    /**
     * A server whose expiration is $days days in the future (still active).
     */
    function serverExpiryExpiringServer(int $days): Server
    {
        $server = createServerModel();

        DB::table('nodes')->where('id', $server->node_id)->update(['fqdn' => '127.0.0.1', 'daemon_listen' => 1]);

        DB::table('servers')->where('id', $server->id)->update([
            'expires_at' => now()->addDays($days),
            'status' => null,
        ]);

        return $server->refresh();
    }
}

beforeEach(function (): void {
    // Pelican enables lazy-loading prevention for unit tests only
    // (AppServiceProvider: `Model::preventLazyLoading($app->runningUnitTests())`),
    // and SuspensionService reads `$server->transfer` before it writes the
    // suspension. A production panel never has that guard, so the command's real
    // path is exercised with it off — the same opt-out the panel's own
    // tests/Filament/App/ListServersTest.php uses.
    Model::preventLazyLoading(false);

    serverExpiryLifecycleBoot();
    serverExpiryLifecycleMigrate();

    Notification::fake();
});

/*
|--------------------------------------------------------------------------
| Master switch: SERVER_EXPIRY_AUTO_SUSPEND
|--------------------------------------------------------------------------
*/

it('suspends an expired server when auto-suspend is enabled by a boolean', function () {
    config()->set('server-expiry.auto_suspend_enabled', true);

    $server = serverExpiryExpiredServer(72);

    [$status] = serverExpiryRunLifecycleCommand();

    expect($status)->toBe(0);
    expect($server->fresh()->isSuspended())->toBeTrue();
    expect($server->fresh()->suspension_reason)->toBe('expiration');
});

it('suspends an expired server when auto-suspend is enabled by an env string', function (string $value) {
    config()->set('server-expiry.auto_suspend_enabled', $value);

    $server = serverExpiryExpiredServer(72);

    [$status] = serverExpiryRunLifecycleCommand();

    expect($status)->toBe(0);
    expect($server->fresh()->isSuspended())->toBeTrue();
    expect($server->fresh()->suspension_reason)->toBe('expiration');
})->with(['true', '1', 'yes']);

it('does not suspend or warn when auto-suspend is disabled by an env string', function (string $value) {
    config()->set('server-expiry.auto_suspend_enabled', $value);

    $expired = serverExpiryExpiredServer(72);
    $expiring = serverExpiryExpiringServer(5);

    [$status, $output] = serverExpiryRunLifecycleCommand();

    expect($status)->toBe(0);
    expect($output)->toContain('Auto-suspend is disabled');
    expect($expired->fresh()->isSuspended())->toBeFalse();
    expect($expired->fresh()->suspension_reason)->toBeNull();

    // Master switch for the WHOLE lifecycle pass: the warning stage must not run
    // either, which is what the README documents.
    expect($expiring->fresh()->expiry_warning_day)->toBeNull();
    Notification::assertNothingSent();
})->with(['false', '0', 'no', '']);

it('does not throw and does not suspend when auto-suspend is malformed', function (string $value) {
    config()->set('server-expiry.auto_suspend_enabled', $value);

    $server = serverExpiryExpiredServer(72);

    [$status, $output] = serverExpiryRunLifecycleCommand();

    expect($status)->toBe(0);
    expect($output)->toContain('Auto-suspend is disabled');
    expect($server->fresh()->isSuspended())->toBeFalse();
})->with(['ture', 'maybe', '  ', '2']);

/*
|--------------------------------------------------------------------------
| Owner notification: SERVER_EXPIRY_NOTIFY_ON_SUSPEND
|--------------------------------------------------------------------------
*/

it('notifies the owner when the notification setting is enabled', function () {
    config()->set('server-expiry.auto_suspend_enabled', 'true');
    config()->set('server-expiry.notify_owner_on_suspend', 'true');

    $server = serverExpiryExpiredServer(72);

    serverExpiryRunLifecycleCommand();

    expect($server->fresh()->isSuspended())->toBeTrue();
    Notification::assertSentTo($server->user, ServerExpiredNotification::class);
});

it('does not notify the owner when the notification setting is disabled', function (string $value) {
    config()->set('server-expiry.auto_suspend_enabled', 'true');
    config()->set('server-expiry.notify_owner_on_suspend', $value);

    $server = serverExpiryExpiredServer(72);

    serverExpiryRunLifecycleCommand();

    // The suspension still happens: the notification setting only governs mail.
    expect($server->fresh()->isSuspended())->toBeTrue();
    expect($server->fresh()->suspension_reason)->toBe('expiration');

    Notification::assertNotSentTo($server->user, ServerExpiredNotification::class);
})->with(['false', '0', 'no', '']);

it('still suspends and closes the claim when owner mail is turned off', function () {
    config()->set('server-expiry.auto_suspend_enabled', 'true');
    config()->set('server-expiry.notify_owner_on_suspend', 'false');

    $server = serverExpiryExpiredServer(72);

    serverExpiryRunLifecycleCommand();

    expect($server->fresh()->isSuspended())->toBeTrue();
    expect($server->fresh()->suspension_reason)->toBe('expiration');

    // The claim must be closed, not left pending/failed: a suppressed notice
    // that stays reclaimable would be retried on every scheduler pass.
    $claim = DB::table('notification_idempotency')
        ->where('server_id', (string) $server->id)
        ->where('notification_type', 'server_expired')
        ->first();

    expect($claim)->not->toBeNull();
    expect($claim->status)->toBe('sent');
});

/*
|--------------------------------------------------------------------------
| Warnings and grace period
|--------------------------------------------------------------------------
*/

it('delivers the expiry warning to the owner and closes its idempotency record', function () {
    config()->set('server-expiry.auto_suspend_enabled', 'true');
    config()->set('server-expiry.warning_days_notice', '7,3,1');

    $server = serverExpiryExpiringServer(5);

    [$status, $output] = serverExpiryRunLifecycleCommand();

    expect($status)->toBe(0);
    expect($output)->toContain('Processed 1 warning(s)');
    expect($server->fresh()->isSuspended())->toBeFalse();

    // The full chain: command -> ExpirationWarning event -> ExpirationWarningListener
    // -> ServerExpiringWarningNotification. Asserting the output alone would pass
    // even when the listener is not wired to the event.
    Notification::assertSentTo($server->user, ServerExpiringWarningNotification::class);

    $claim = DB::table('notification_idempotency')
        ->where('server_id', (string) $server->id)
        ->where('notification_type', 'expiry_warning')
        ->where('identifier', '7')
        ->first();

    expect($claim)->not->toBeNull();
    expect($claim->status)->toBe('sent');
    expect($claim->sent_at)->not->toBeNull();
});

it('does not deliver an expiry warning twice for the same threshold', function () {
    config()->set('server-expiry.auto_suspend_enabled', 'true');
    config()->set('server-expiry.warning_days_notice', '7,3,1');

    $server = serverExpiryExpiringServer(5);

    serverExpiryRunLifecycleCommand();
    Notification::assertSentTo($server->user, ServerExpiringWarningNotification::class);

    // A second pass must not re-send: the idempotency row is claimed as sent.
    serverExpiryRunLifecycleCommand();

    Notification::assertSentToTimes($server->user, ServerExpiringWarningNotification::class, 1);
});

/*
|--------------------------------------------------------------------------
| Renewal and set listeners, now that they are actually wired
|--------------------------------------------------------------------------
*/

it('handles ExpirationSet and ServerRenewed without throwing on the value object', function (bool $permanent) {
    $server = serverExpiryExpiringServer(30);

    $expiration = $permanent
        ? ExpirationDate::permanent()
        : ExpirationDate::fromDateTime(new DateTimeImmutable('+30 days'));

    app(ExpirationSetListener::class)
        ->handle(new ExpirationSet($server->id, $expiration, new DateTimeImmutable('now')));

    app(ServerRenewedListener::class)
        ->handle(new ServerRenewed($server->id, $expiration, new DateTimeImmutable('now')));

    // Reaching here means neither listener tried to cast the value object to a
    // string, which used to throw out of the renewal path.
    expect(true)->toBeTrue();
})->with([true, false]);

it('renews a suspended server through the service without throwing', function () {
    config()->set('server-expiry.auto_suspend_enabled', 'true');

    $server = serverExpiryExpiredServer(72);

    // Suspended by the lifecycle, then renewed: renew() dispatches ServerRenewed,
    // which reaches the listener that used to cast the value object to a string.
    serverExpiryRunLifecycleCommand();
    expect($server->fresh()->isSuspended())->toBeTrue();

    $service = app(ExpirationService::class);
    $service->renew($server->id, ExpirationDate::fromDateTime(new DateTimeImmutable('+30 days')));

    expect($service->isExpired($server->id))->toBeFalse();
    expect($service->getRepository()->getExpiration($server->id)->isPermanent())->toBeFalse();
});

it('suspends an expired server with the documented zero grace period', function () {
    config()->set('server-expiry.auto_suspend_enabled', 'true');
    config()->set('server-expiry.grace_period_hours', '0');

    $server = serverExpiryExpiredServer(1);

    serverExpiryRunLifecycleCommand();

    expect($server->fresh()->isSuspended())->toBeTrue();
});

it('respects a positive grace period before suspending', function () {
    config()->set('server-expiry.auto_suspend_enabled', 'true');
    config()->set('server-expiry.grace_period_hours', '48');

    $insideGrace = serverExpiryExpiredServer(5);
    $pastGrace = serverExpiryExpiredServer(72);

    serverExpiryRunLifecycleCommand();

    expect($insideGrace->fresh()->isSuspended())->toBeFalse();
    expect($pastGrace->fresh()->isSuspended())->toBeTrue();
});
