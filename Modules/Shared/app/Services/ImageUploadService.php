<?php

namespace Modules\Shared\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class ImageUploadService
{
    public function resolveDisk(?string $disk = null): string
    {
        return $disk ?? (string) config('filesystems.public_disk', config('filesystems.default', 's3'));
    }

    public function store(UploadedFile $file, string $directory, ?string $disk = null, ?string $replacePath = null): string
    {
        $targetDisk = $this->resolveDisk($disk);
        $storage = Storage::disk($targetDisk);

        if ($replacePath !== null && $replacePath !== '' && $storage->exists($replacePath)) {
            $storage->delete($replacePath);
        }

        return (string) $file->store($directory, $targetDisk);
    }

    public function delete(?string $path, ?string $disk = null): bool
    {
        if ($path === null || $path === '') {
            return false;
        }

        $storage = Storage::disk($this->resolveDisk($disk));
        if (! $storage->exists($path)) {
            return false;
        }

        return $storage->delete($path);
    }

    public function exists(?string $path, ?string $disk = null): bool
    {
        if ($path === null || $path === '') {
            return false;
        }

        return Storage::disk($this->resolveDisk($disk))->exists($path);
    }

    public function url(?string $path, ?string $disk = null): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return Storage::disk($this->resolveDisk($disk))->url($path);
    }
}
