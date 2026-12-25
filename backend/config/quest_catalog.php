<?php

return [
    'enabled' => env('QUEST_CATALOG_CACHE_ENABLED', true),
    'store' => env('QUEST_CATALOG_CACHE_STORE'),
    'metrics_enabled' => env('QUEST_CATALOG_METRICS_ENABLED', false),
    'metrics_connection' => env('QUEST_CATALOG_METRICS_CONNECTION', 'cache'),
    'metrics_prefix' => env('QUEST_CATALOG_METRICS_PREFIX', 'quest-catalog:metrics:v1'),
];
