<?php

return [
    'default' => env('FILESYSTEM_DISK', 'local'),

    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
        ],
        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL') . '/storage',
            'visibility' => 'public',
            'throw' => false,
        ],
        'beneficiary_documents' => [
            'driver' => 'local',
            'root' => storage_path('app/private/beneficiary-documents'),
            'visibility' => 'private',
            'directory_visibility' => 'private',
            'throw' => true,
        ],
        'donor_documents' => [
            'driver' => 'local',
            'root' => storage_path('app/private/donor-documents'),
            'visibility' => 'private',
            'directory_visibility' => 'private',
            'throw' => true,
        ],
        'volunteer_documents' => [
            'driver' => 'local',
            'root' => storage_path('app/private/volunteer-documents'),
            'visibility' => 'private',
            'directory_visibility' => 'private',
            'throw' => true,
        ],
    ],

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],
];
