<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Intercom API Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for direct Intercom API integration.
    |
    */
    'token' => env('INTERCOM_TOKEN'),
    'api_version' => env('INTERCOM_API_VERSION', '2.13'),
    'base_url' => env('INTERCOM_BASE_URL', 'https://api.intercom.io'),
    'workspace_id' => env('INTERCOM_WORKSPACE_ID'),
    'service_name' => env('INTERCOM_SERVICE_NAME', env('APP_NAME')),
    'enabled' => filter_var(env('INTERCOM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'fail_silently' => filter_var(env('INTERCOM_FAIL_SILENTLY', true), FILTER_VALIDATE_BOOLEAN),
    'timeout' => env('INTERCOM_TIMEOUT', 10),
    'batch_size' => env('INTERCOM_BATCH_SIZE', 50),
    'event_prefix' => env('INTERCOM_EVENT_PREFIX', 'nui'),
    // Seconds IntercomListener waits before its one retry of an event that 404ed because the
    // user's contact did not exist yet (the contact create was still queued behind it).
    'contact_retry_delay' => (int) env('INTERCOM_CONTACT_RETRY_DELAY', 10),
];
