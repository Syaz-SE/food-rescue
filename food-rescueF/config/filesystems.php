<?php

return [
    'disks' => [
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
];
