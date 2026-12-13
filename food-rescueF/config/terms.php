<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Terms & Conditions Versioning
    |--------------------------------------------------------------------------
    |
    | Fallback configuration when no published record exists in the
    | `terms_versions` table. When a new version is published via
    | TermsService / Artisan / Admin API, database records take precedence.
    |
    */
    'current_version' => env('TERMS_CURRENT_VERSION', '1.0'),

    'require_reacceptance' => (bool) env('TERMS_REQUIRE_REACCEPTANCE', false),

    'published_at' => env('TERMS_PUBLISHED_AT', '2026-01-01T00:00:00Z'),

    'title' => 'سياسات وشروط استخدام منصة إكرام',
];
