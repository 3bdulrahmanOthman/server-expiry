<?php

declare(strict_types=1);

namespace SquadronStrike\ServerExpiry\Listeners;

use Illuminate\Support\Facades\Log;
use SquadronStrike\ServerExpiry\Domain\Events\ServerRenewed;
use SquadronStrike\ServerExpiry\Domain\Expiration\ValueObjects\ExpirationDate;

/**
 * Handle the ServerRenewed event.
 */
class ServerRenewedListener
{
    /**
     * Create the event listener.
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     */
    public function handle(ServerRenewed $event): void
    {
        // ExpirationDate is a value object, not a string: interpolating it threw
        // "Object of class ... could not be converted to string" out of the
        // renewal path the moment this listener was actually wired to the event.
        Log::debug("Server Expiry Plugin: Server ID {$event->serverId} renewed to {$this->describe($event->expirationDate)}.");
    }

    /**
     * Render an expiration date for a log line.
     */
    private function describe(ExpirationDate $expirationDate): string
    {
        if ($expirationDate->isPermanent()) {
            return 'permanent';
        }

        return $expirationDate->getDateTime()?->format('Y-m-d H:i:s') ?? 'unknown';
    }
}
