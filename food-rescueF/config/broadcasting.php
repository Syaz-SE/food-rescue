<?php

// Laragon may be accessed through a LAN address that changes with the network.
// The local publisher can always reach its co-located HTTP listener on loopback.
$localListener = env('APP_ENV') === 'local' && env('REVERB_SERVER_HOST') === '0.0.0.0'
    && env('REVERB_SCHEME', 'http') === 'http'
    && (int) env('REVERB_SERVER_PORT', 8080) === (int) env('REVERB_PORT', 8080)
    && preg_match('/^(192\.168\.|10\.|172\.(1[6-9]|2\d|3[01])\.)/', (string) env('REVERB_HOST'));

return [
    'default' => env('BROADCAST_CONNECTION', env('BROADCAST_DRIVER', 'log')),

    'connections' => [
        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            'options' => [
                'host' => env('REVERB_PUBLISH_HOST', $localListener ? '127.0.0.1' : env('REVERB_HOST', '127.0.0.1')),
                'port' => (int) env('REVERB_PORT', 8080),
                'scheme' => env('REVERB_SCHEME', 'http'),
                'useTLS' => env('REVERB_SCHEME', 'http') === 'https',
            ],
            'client_options' => [
                'timeout' => (float) env('REVERB_CLIENT_TIMEOUT', 5.0),
                'connect_timeout' => (float) env('REVERB_CLIENT_CONNECT_TIMEOUT', 3.0),
            ],
        ],

        'pusher' => [
            'driver' => 'pusher',
            'key' => env('PUSHER_APP_KEY'),
            'secret' => env('PUSHER_APP_SECRET'),
            'app_id' => env('PUSHER_APP_ID'),
            'options' => [
                'cluster' => env('PUSHER_APP_CLUSTER'),
                'host' => env('PUSHER_HOST') ?: 'api-'.env('PUSHER_APP_CLUSTER', 'mt1').'.pusher.com',
                'port' => env('PUSHER_PORT', 443),
                'scheme' => env('PUSHER_SCHEME', 'https'),
                'encrypted' => true,
                'useTLS' => env('PUSHER_SCHEME', 'https') === 'https',
            ],
            'client_options' => [],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],
    ],
];
