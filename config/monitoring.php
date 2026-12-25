<?php

return [

    /*
     * Heartbeats, as addresses to call every five minutes. Uptime Kuma's push monitors work, and so does any
     * service that alerts when the calls stop. The addresses hold a token, so treat them as secrets.
     * Empty means no heartbeat.
     */
    'scheduler_heartbeat_url' => env('MONITORING_SCHEDULER_HEARTBEAT_URL'),

    // Called by a job on the default queue, so it proves that a worker is taking jobs.
    'queue_heartbeat_url' => env('MONITORING_QUEUE_HEARTBEAT_URL'),

    /*
     * False sends the class and stack trace of an error, but no message. Use it where a message could hold
     * something that masking cannot recognise, such as a patient's name.
     */
    'send_messages' => env('MONITORING_SEND_MESSAGES', true),

];
