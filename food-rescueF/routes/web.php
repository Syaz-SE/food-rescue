<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// Serve uploaded food images from the public disk when not handled directly by the web server symlink.
Route::get('/storage/foods/{filename}', function (string $filename) {
    $path = 'foods/' . $filename;
    $disk = Storage::disk('public');
    abort_unless($disk->exists($path), 404);

    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $contentType = match ($extension) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        default => 'application/octet-stream',
    };

    return response($disk->get($path), 200, [
        'Content-Type' => $contentType,
        'Cache-Control' => 'public, max-age=86400',
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->where('filename', '[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)');

// SPA: every non-API route serves the React shell.
// React Router takes over routing client-side.
Route::get('/{any?}', function () {
    return view('app');
})->where('any', '^(?!api|storage/foods/).*$');
