<?php

return [
    // The project's original environment names its cache store CACHE_DRIVER.
    'limiter' => env('CACHE_STORE', env('CACHE_DRIVER', 'file')),
];
