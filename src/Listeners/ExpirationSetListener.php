<?php

declare(strict_types=1);

namespace SquadronStrike\ServerExpiry\Listeners;

use Illuminate\Support\Facades\Log;
use SquadronStrike\ServerExpiry\Domain\Events\ExpirationSet;
use SquadronStrike\ServerExpiry\Domain\Expiration\ValueObjects\ExpirationDate;

/**
 * Handle the ExpirationSet event.
 */
class ExpirationSetListener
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
    public function handle(ExpirationSet $event): void
    {
        // ExpirationDate is a value object, not a string — see ServerRenewedListener.
        Log::debug("Server Expiry Plugin: Expiration set for server ID {$event->serverId} to {$this->describe($event->expirationDate)}.");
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
