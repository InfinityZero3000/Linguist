<?php

return [
    // Upload and apply behind one flag: no partial rollout.
    'file_catalog_import' => (bool) env('FEATURE_FILE_CATALOG_IMPORT', false),
    'ai' => (bool) env('FEATURE_AI', false),
    'voice' => (bool) env('FEATURE_VOICE', false),
    'youtube_listening' => (bool) env('FEATURE_YOUTUBE_LISTENING', false),
    'supervision' => (bool) env('FEATURE_SUPERVISION', false),
    'operations' => (bool) env('FEATURE_OPERATIONS', false),
];
