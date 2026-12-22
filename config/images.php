<?php

return [
    'enabled' => env('IMAGE_OPTIMIZE', true),
    'quality' => (int) env('IMAGE_QUALITY', 80),
    'prefer_webp' => env('IMAGE_PREFER_WEBP', true),
    'max_width' => [
        'default' => (int) env('IMAGE_MAX_WIDTH', 1920),
        'sliders' => 1920,
        'news/images' => 1600,
        'news/featured' => 1600,
        'courses/images' => 1200,
    ],
    'max_pixels' => (int) env('IMAGE_MAX_PIXELS', 40_000_000),
];
