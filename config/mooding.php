<?php

return [
    'base_url' => env('MOODING_BASE_URL'),
    'integration_key' => env('INTEGRATION_KEY'),
    'integration_secret' => env('INTEGRATION_SECRET'),
    'master_sync_path' => env('MOODING_MASTER_SYNC_PATH', '/api/integrations/face-attendance/master-sync/{company}'),
    'events_path' => env('MOODING_EVENTS_PATH', '/api/integrations/face-attendance/events'),
    'next_type_path' => env('MOODING_NEXT_TYPE_PATH', '/api/integrations/face-attendance/next-type'),
    'next_type_method' => strtoupper(env('MOODING_NEXT_TYPE_METHOD', 'POST')),
    'company_ids' => array_values(array_filter(array_map(
        static fn (string $companyId): string => trim($companyId),
        explode(',', (string) env('MOODING_COMPANY_IDS', ''))
    ))),
    'connect_timeout' => (int) env('MOODING_CONNECT_TIMEOUT', 5),
    'timeout' => (int) env('MOODING_TIMEOUT', 30),
    'snapshot_max_length' => (int) env('MOODING_SNAPSHOT_MAX_LENGTH', 2800000),
];
