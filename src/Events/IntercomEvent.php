<?php

namespace NuiMarkets\LaravelSharedUtils\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class IntercomEvent
{
    use Dispatchable, SerializesModels;

    public string $userId;

    public string $event;

    public array $properties;

    public ?string $tenantId;

    /**
     * Unix time the event happened, sent to Intercom as created_at. Taken when the event is
     * fired, so a queued or retried send still reports when it happened. Null only on an
     * event serialized before this property existed; the service then uses the send time.
     */
    public ?int $occurredAt = null;

    /**
     * Create a new event instance.
     */
    public function __construct(string $userId, string $event, array $properties = [], ?string $tenantId = null, ?int $occurredAt = null)
    {
        $this->userId = $userId;
        $this->event = $event;
        $this->properties = $properties;
        $this->tenantId = $tenantId;
        $this->occurredAt = $occurredAt ?? time();

    }
}
