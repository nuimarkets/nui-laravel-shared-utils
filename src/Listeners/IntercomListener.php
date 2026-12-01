<?php

namespace NuiMarkets\LaravelSharedUtils\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use NuiMarkets\LaravelSharedUtils\Events\IntercomEvent;
use NuiMarkets\LaravelSharedUtils\Services\IntercomEventResult;
use NuiMarkets\LaravelSharedUtils\Services\IntercomService;

class IntercomListener implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * The first send plus at most one retry for a contact that does not exist yet (see
     * handle()). handle() never throws, so this bounds only that retry, whatever --tries the
     * worker runs with: a worker on --tries=1 would otherwise fail the released job unrun.
     */
    public int $tries = 2;

    /**
     * Handle the event.
     */
    public function handle(IntercomEvent $event): void
    {
        $intercomService = app(IntercomService::class);

        // Only process if Intercom is enabled
        if (! $intercomService->isEnabled()) {
            return;
        }

        try {
            // Add tenant context if available
            $properties = $event->properties;
            if ($event->tenantId) {
                $properties['tenant_id'] = $event->tenantId;
            }

            // Log incoming event data for debugging
            Log::info('IntercomListener processing event', [
                'feature' => 'intercom',
                'service' => $intercomService->getServiceName(),
                'user_id' => $event->userId,
                'event' => $event->event,
                'properties' => $properties,
                'tenant_id' => $event->tenantId,
            ]);

            // Track the event
            // created_at is when the event happened, so a retry does not restamp it.
            $result = $intercomService->trackEventResult(
                $event->userId,
                $event->event,
                $properties,
                $event->occurredAt
            );

            // A user's first event can reach Intercom before their contact does: the service
            // that fires it usually queues the contact create in the same request, and a FIFO
            // worker runs this job first. Put the event back on the queue once, behind that
            // create, instead of losing it. Nothing is created here: the contact belongs to
            // the service's own sync, which carries its attributes.
            if ($result === IntercomEventResult::ContactNotFound && $this->canWaitForContact($event)) {
                $delay = (int) config('intercom.contact_retry_delay', 10);

                Log::info('Intercom contact not found, retrying the event once', [
                    'feature' => 'intercom',
                    'service' => $intercomService->getServiceName(),
                    'user_id' => $event->userId,
                    'event' => $event->event,
                    'tenant_id' => $event->tenantId,
                    'retry_in_seconds' => $delay,
                ]);

                $this->release($delay);

                return;
            }

            if ($result !== IntercomEventResult::Tracked) {
                Log::warning('Intercom event tracking failed', [
                    'feature' => 'intercom',
                    'service' => $intercomService->getServiceName(),
                    'user_id' => $event->userId,
                    'event' => $event->event,
                    'tenant_id' => $event->tenantId,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Intercom listener exception', [
                'feature' => 'intercom',
                'service' => $intercomService->getServiceName(),
                'user_id' => $event->userId,
                'event' => $event->event,
                'error' => $e->getMessage(),
                'tenant_id' => $event->tenantId,
            ]);

            // Don't fail the job, just log the error
            // This prevents blocking other operations if Intercom is down
        }
    }

    /**
     * Whether a 404 on this event is worth one more try once its contact has been created.
     *
     * Only a queued first attempt qualifies. A synchronous run cannot be retried: called
     * directly it has no job, and on the sync queue driver its SyncJob only marks itself
     * released and never runs again. A second 404 means no create was coming, so retrying
     * again would only loop. Only an
     * email-keyed event qualifies, because server-side contact syncs key contacts by email;
     * an event keyed by any other id (a uuid) has no create on its way.
     */
    private function canWaitForContact(IntercomEvent $event): bool
    {
        if ($this->job === null || $this->job instanceof SyncJob || $this->attempts() > 1) {
            return false;
        }

        return filter_var($event->userId, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Handle a job failure.
     */
    public function failed(IntercomEvent $event, \Throwable $exception): void
    {
        $intercomService = app(IntercomService::class);

        Log::error('Intercom listener job failed', [
            'feature' => 'intercom',
            'service' => $intercomService->getServiceName(),
            'user_id' => $event->userId,
            'event' => $event->event,
            'tenant_id' => $event->tenantId,
            'error' => $exception->getMessage(),
        ]);
    }
}
