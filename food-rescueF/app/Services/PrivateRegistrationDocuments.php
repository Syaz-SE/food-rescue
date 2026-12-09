<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToReadFile;
use RuntimeException;
use Throwable;

class PrivateRegistrationDocuments
{
    public function available(string $disk, Model $profile, array $documents): array
    {
        $storage = Storage::disk($disk);
        $available = [];
        foreach ($documents as $document) {
            $path = $profile->getAttribute($document.'_path');
            $available[$document] = $path && $storage->exists($path);
        }

        return $available;
    }

    public function store(string $disk, Model $profile, string $directory, array $documents, array &$newPaths): void
    {
        $storage = Storage::disk($disk);
        foreach ($documents as $document => $file) {
            /** @var UploadedFile $file */
            $extension = match ($file->getMimeType()) {
                'application/pdf' => 'pdf',
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
            };
            $name = Str::uuid().'.'.$extension;
            $path = $directory.'/'.$name;
            $newPaths[] = $path;

            if ($storage->putFileAs($directory, $file, $name) !== $path) {
                throw new RuntimeException('Document write failed.');
            }

            $profile->setAttribute($document.'_path', $path);
        }
    }

    public function download(string $disk, ?Model $profile, string $document)
    {
        $path = $profile?->getAttribute($document.'_path');
        abort_unless($path, 404);

        try {
            $stream = Storage::disk($disk)->readStream($path);
        } catch (UnableToReadFile) {
            abort(404);
        }
        abort_unless(is_resource($stream), 404);

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $contentType = match ($extension) {
            'pdf' => 'application/pdf',
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };

        return response()->streamDownload(function () use ($stream) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $document.'.'.$extension, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function removeFailedUploads(string $disk, array $paths): void
    {
        if (!$paths) {
            return;
        }
        try {
            if (!Storage::disk($disk)->delete($paths)) {
                Log::warning('Could not remove failed registration uploads.');
            }
        } catch (Throwable $exception) {
            Log::warning('Could not remove failed registration uploads.', ['exception_type' => $exception::class]);
        }
    }
}
