<?php

return [
    'disks' => [
        'donor_documents' => [
            'driver' => 'local',
            'root' => storage_path('app/private/donor-documents'),
            'visibility' => 'private',
            'directory_visibility' => 'private',
            'throw' => true,
        ],
    ],
];
