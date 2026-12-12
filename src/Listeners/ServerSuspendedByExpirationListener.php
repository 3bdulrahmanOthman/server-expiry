<?php

declare(strict_types=1);

namespace SquadronStrike\ServerExpiry\Listeners;

use App\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use SquadronStrike\ServerExpiry\Application\Services\ExpirationService;
use SquadronStrike\ServerExpiry\Domain\Events\ServerSuspendedByExpiration;
use SquadronStrike\ServerExpiry\Notifications\ServerExpiredNotification;

/**
 * Handle the ServerSuspendedByExpiration event.
 * Sends the actual expiration notification and records idempotency.
 */
class ServerSuspendedByExpirationListener
{
    public function __construct(
        private readonly ExpirationService $expirationService
    ) {}

    /**
     * Handle the event.
     */
    public function handle(ServerSuspendedByExpiration $event): void
    {
        $serverId = $event->serverId;
        $notificationType = 'server_expired';
        $identifier = 'expiration'; // We use a fixed string for expiration notifications

        // SERVER_EXPIRY_NOTIFY_ON_SUSPEND is documented as the switch for this
        // notification ("Send an email and in-panel notification when a server is
        // auto-suspended"), and the standalone SuspendExpiredServersCommand has
        // always honoured it. This listener did not, so turning the setting off
        // still mailed every owner whose server expired. The claim is closed as
        // sent — not failed — so a suppressed notification is never retried and
        // the operator's choice costs nothing per server.
        if (! $this->expirationService->isNotifyOwnerOnSuspendEnabled()) {
            $this->closeClaimAsSent($serverId, $notificationType, $identifier);

            Log::info("Server Expiry Plugin: Owner notification disabled (SERVER_EXPIRY_NOTIFY_ON_SUSPEND); skipped the suspension notice for server ID {$serverId}.");

            return;
        }

        $server = Server::find($serverId);
        if (! $server || ! $server->user) {
            // Mark as failed so it's not retried (server doesn't exist or has no user)
            try {
                DB::table('notification_idempotency')
                    ->where('server_id', $serverId)
                    ->where('notification_type', $notificationType)
                    ->where('identifier', $identifier)
                    ->update([
                        'status' => 'failed',
                        'last_attempt_at' => now(),
                    ]);
            } catch (\Exception $e) {
                // Log but don't throw - we already have the server issue
                Log::warning("Server Expiry Plugin: Could not update idempotency for non-existent/serverless server ID {$serverId}: {$e->getMessage()}");
            }

            return;
        }

        try {
            // Send the notification synchronously
            Notification::sendNow(
                $server->user,
                new ServerExpiredNotification($server)
            );

            // Update the idempotency record to sent
            DB::table('notification_idempotency')
                ->where('server_id', $serverId)
                ->where('notification_type', $notificationType)
                ->where('identifier', $identifier)
                ->update([
                    'status' => 'sent',
                    'sent_at' => now(),
                ]);
        } catch (\Throwable $exception) {
            // Log the error
            Log::error(
                "Server Expiry Plugin: Failed to send expiration notification for server ID {$serverId}: {$exception->getMessage()}"
            );

            // Update the idempotency record to failed
            DB::table('notification_idempotency')
                ->where('server_id', $serverId)
                ->where('notification_type', $notificationType)
                ->where('identifier', $identifier)
                ->update([
                    'status' => 'failed',
                    'last_attempt_at' => now(),
                ]);

            // Re-throw to let the caller handle the failure (if any)
            throw $exception;
        }
    }

    /**
     * Close an idempotency claim without delivering anything.
     *
     * 'sent' is the only terminal status the table defines; 'failed' and a
     * stale 'processing' row are both reclaimable, which would make a suppressed
     * notification retry forever.
     */
    private function closeClaimAsSent(int|string $serverId, string $notificationType, string $identifier): void
    {
        try {
            DB::table('notification_idempotency')
                ->where('server_id', $serverId)
                ->where('notification_type', $notificationType)
                ->where('identifier', $identifier)
                ->update([
                    'status' => 'sent',
                    'sent_at' => now(),
                ]);
        } catch (\Exception $exception) {
            Log::warning("Server Expiry Plugin: Could not close the suppressed notification claim for server ID {$serverId}: {$exception->getMessage()}");
        }
    }
}
