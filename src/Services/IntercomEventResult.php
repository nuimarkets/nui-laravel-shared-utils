<?php

declare(strict_types=1);

namespace NuiMarkets\LaravelSharedUtils\Services;

/**
 * What happened to one event sent with IntercomService::trackEventResult().
 */
enum IntercomEventResult
{
    /** Intercom accepted the event. */
    case Tracked;

    /** Intercom answered 404: no contact matches the event's email or external_id yet. */
    case ContactNotFound;

    /** Intercom answered with any other error status, or the request threw. */
    case Failed;

    /** Nothing was sent: Intercom is disabled, or the user id or event name is empty. */
    case Skipped;
}
