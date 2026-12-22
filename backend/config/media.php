<?php

return [
    // MiB, not decimal MB. Limits apply to the input and the stored output.
    'avatar_bytes' => 4 * 1024 * 1024,
    'image_bytes' => 8 * 1024 * 1024,
    'video_bytes' => 20 * 1024 * 1024,
    'video_output_bytes' => 8 * 1024 * 1024,
    'videos_per_quest' => 1,
    // Missing worker configuration fails closed for video only.
    'video_spool_dir' => env('VIDEO_SPOOL_DIR'),
    'video_wait_seconds' => 35,
    'quest_bytes' => 40 * 1024 * 1024,
    'account_quest_bytes' => 200 * 1024 * 1024,
    'account_quests' => 100,
    'avatar_dimension' => 2048,
    'avatar_pixels' => 4_000_000,
    'image_dimension' => 4096,
    'image_pixels' => 12_000_000,
    'profile_body_bytes' => 5 * 1024 * 1024,
    'quest_body_bytes' => 42 * 1024 * 1024,
];
