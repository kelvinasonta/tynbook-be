<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Synchronous Export Threshold
    |--------------------------------------------------------------------------
    |
    | Exports with row counts at or below this threshold stream immediately.
    | Larger exports are queued in the background and trigger a notification
    | when ready for download on the Data Ownership / Exports page.
    |
    */
    'sync_threshold' => (int) env('EXPORT_SYNC_THRESHOLD', 1000),

    /*
    |--------------------------------------------------------------------------
    | Queued Export Retention (Hours)
    |--------------------------------------------------------------------------
    */
    'retention_hours' => (int) env('EXPORT_RETENTION_HOURS', 48),
];
