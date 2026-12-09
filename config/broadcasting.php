<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Broadcaster
    |--------------------------------------------------------------------------
    | "reverb" (self-hosted Laravel Reverb) or "pusher" (hosted Pusher Channels) pushes the
    | broadcaster live feed and the mobile app match events over WebSocket.
    */

    'default' => env('BROADCAST_CONNECTION', 'null'),

    'connections' => [

        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            // Where THIS backend sends events. Point it at the local Reverb process
            // (e.g. 127.0.0.1:8080 http) to skip the public proxy and save time.
            'options' => [
                'host' => env('REVERB_BACKEND_HOST', env('REVERB_HOST')),
                'port' => env('REVERB_BACKEND_PORT', env('REVERB_PORT', 443)),
                'scheme' => env('REVERB_BACKEND_SCHEME', env('REVERB_SCHEME', 'https')),
                'useTLS' => env('REVERB_BACKEND_SCHEME', env('REVERB_SCHEME', 'https')) === 'https',
            ],
            'client_options' => [
                'timeout' => 2,
            ],
            // Public address the MOBILE APP connects to (returned by GET /api/realtime/config).
            'public' => [
                'host' => env('REVERB_HOST'),
                'port' => (int) env('REVERB_PORT', 443),
                'scheme' => env('REVERB_SCHEME', 'https'),
            ],
        ],

        // Hosted Pusher Channels: works on shared hosting (the backend only makes HTTPS calls).
        // Mobile apps connect with any Pusher client using PUSHER_APP_KEY + PUSHER_APP_CLUSTER.
        'pusher' => [
            'driver' => 'pusher',
            'key' => env('PUSHER_APP_KEY'),
            'secret' => env('PUSHER_APP_SECRET'),
            'app_id' => env('PUSHER_APP_ID'),
            'options' => [
                'cluster' => env('PUSHER_APP_CLUSTER', 'ap2'),
                'useTLS' => true,
            ],
            'client_options' => [
                'timeout' => 2,
            ],
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

];
