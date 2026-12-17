<?php

namespace Modules\Shared\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class ImageUploadService
{
    /** @var array<int, string> */
    public const ALLOWED_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp'];

    /** @var array<int, string> */
    public const ALLOWED_MIMES = ['image/png', 'image/jpeg', 'image/webp'];

    public const DEFAULT_MAX_BYTES = 2 * 1024 * 1024; // 2 MB

    public const MAX_PIXEL_DIMENSION = 4096; // Decompression-bomb ceiling

    public const DEFAULT_OUTPUT_MAX_DIMENSION = 1200;

    public const DEFAULT_WEBP_QUALITY = 85;

    public function resolveDisk(?string $disk = null): string
    {
        return $disk ?? (string) config('filesystems.public_disk', config('filesystems.default', 's3'));
    }

    /**
     * Strictly vet, strip metadata, convert to WebP, and upload a single image to S3/configured disk.
     *
     * @param  array{max_bytes?: int, max_dimension?: int, quality?: int, allowed_extensions?: array<int, string>}  $options
     */
    public function store(
        UploadedFile $file,
        string $directory,
        ?string $disk = null,
        ?string $replacePath = null,
        array $options = [],
    ): string {
        $webpBytes = $this->vetAndConvertToWebp($file, $options);

        $targetDisk = $this->resolveDisk($disk);
        $storage = Storage::disk($targetDisk);

        if ($replacePath !== null && $replacePath !== '' && $storage->exists($replacePath)) {
            $storage->delete($replacePath);
        }

        $cleanDirectory = trim($directory, '/');
        $filename = Str::uuid()->toString().'.webp';
        $path = $cleanDirectory !== '' ? "{$cleanDirectory}/{$filename}" : $filename;

        $written = $storage->put($path, $webpBytes, [
            'visibility' => 'private',
            'ContentType' => 'image/webp',
        ]);

        if (! $written) {
            throw new RuntimeException('Failed to upload sanitized WebP image to storage.');
        }

        return $path;
    }

    /**
     * Validate an exact/bounded number of uploaded images, convert each to WebP, and upload to storage.
     *
     * @param  array<int, UploadedFile>  $files
     * @param  array{max_bytes?: int, max_dimension?: int, quality?: int, allowed_extensions?: array<int, string>}  $options
     * @return array<int, string>
     */
    public function storeMany(
        array $files,
        string $directory,
        int $minCount = 1,
        int $maxCount = 5,
        ?string $disk = null,
        array $options = [],
    ): array {
        $count = count($files);
        if ($count < $minCount) {
            throw new InvalidArgumentException("At least {$minCount} image(s) required.");
        }
        if ($count > $maxCount) {
            throw new InvalidArgumentException("Maximum {$maxCount} image(s) allowed per upload.");
        }

        $paths = [];
        try {
            foreach ($files as $file) {
                if (! $file instanceof UploadedFile) {
                    throw new InvalidArgumentException('Every uploaded item must be a valid image file.');
                }
                $paths[] = $this->store($file, $directory, $disk, null, $options);
            }
        } catch (\Throwable $e) {
            // Roll back any already-uploaded files if a later image in the batch fails vetting
            foreach ($paths as $uploadedPath) {
                $this->delete($uploadedPath, $disk);
            }
            throw $e;
        }

        return $paths;
    }

    /**
     * Vet magic bytes, extension, dimensions, strip EXIF/embedded payloads, and re-encode to WebP.
     *
     * @param  array{max_bytes?: int, max_dimension?: int, quality?: int, allowed_extensions?: array<int, string>}  $options
     */
    public function vetAndConvertToWebp(UploadedFile $file, array $options = []): string
    {
        if (! $file->isValid()) {
            throw new InvalidArgumentException('Uploaded image failed transfer validation.');
        }

        $maxBytes = (int) ($options['max_bytes'] ?? self::DEFAULT_MAX_BYTES);
        $size = (int) ($file->getSize() ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            $maxMb = round($maxBytes / (1024 * 1024), 2);
            throw new InvalidArgumentException("Image size must be between 1 byte and {$maxMb} MB.");
        }

        $allowedExtensions = $options['allowed_extensions'] ?? self::ALLOWED_EXTENSIONS;
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if ($ext === '' || ! in_array($ext, $allowedExtensions, true)) {
            throw new InvalidArgumentException(
                'Invalid image extension. Allowed: '.implode(', ', $allowedExtensions).'.'
            );
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath) || $realPath === '' || ! is_file($realPath)) {
            throw new InvalidArgumentException('Unable to read uploaded image file.');
        }

        // Magic-byte MIME inspection (never trust client-supplied Content-Type)
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower((string) $finfo->file($realPath));
        if (! in_array($detectedMime, self::ALLOWED_MIMES, true)) {
            throw new InvalidArgumentException("Unsupported or spoofed image MIME type ({$detectedMime}).");
        }

        // Ensure extension matches actual magic-byte MIME
        $expectedMimesForExt = match ($ext) {
            'png' => ['image/png'],
            'jpg', 'jpeg' => ['image/jpeg'],
            'webp' => ['image/webp'],
            default => [],
        };
        if (! in_array($detectedMime, $expectedMimesForExt, true)) {
            throw new InvalidArgumentException('Image file extension does not match its actual file signature.');
        }

        $imageInfo = @getimagesize($realPath);
        if (! is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
            throw new InvalidArgumentException('Corrupted or unreadable image file.');
        }

        [$width, $height] = [(int) $imageInfo[0], (int) $imageInfo[1]];
        if ($width <= 0 || $height <= 0 || $width > self::MAX_PIXEL_DIMENSION || $height > self::MAX_PIXEL_DIMENSION) {
            throw new InvalidArgumentException(
                'Image dimensions must be between 1x1 and '.self::MAX_PIXEL_DIMENSION.'x'.self::MAX_PIXEL_DIMENSION.' pixels.'
            );
        }

        if (! function_exists('imagewebp')) {
            throw new RuntimeException('GD WebP extension is not enabled on this server.');
        }

        $source = match ($detectedMime) {
            'image/png' => @imagecreatefrompng($realPath),
            'image/jpeg' => @imagecreatefromjpeg($realPath),
            'image/webp' => @imagecreatefromwebp($realPath),
            default => false,
        };

        if ($source === false) {
            throw new InvalidArgumentException('Image payload could not be decoded safely.');
        }

        $maxDim = max(64, (int) ($options['max_dimension'] ?? self::DEFAULT_OUTPUT_MAX_DIMENSION));
        $quality = max(50, min(100, (int) ($options['quality'] ?? self::DEFAULT_WEBP_QUALITY)));

        try {
            $targetWidth = $width;
            $targetHeight = $height;
            if ($width > $maxDim || $height > $maxDim) {
                $ratio = min($maxDim / $width, $maxDim / $height);
                $targetWidth = max(1, (int) round($width * $ratio));
                $targetHeight = max(1, (int) round($height * $ratio));
            }

            // Redraw onto a clean true-color canvas (strips EXIF, GPS, comments, and polyglot tails)
            $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
            if ($canvas === false) {
                throw new RuntimeException('Unable to allocate image canvas.');
            }

            try {
                imagealphablending($canvas, false);
                imagesavealpha($canvas, true);
                $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
                if ($transparent !== false) {
                    imagefilledrectangle($canvas, 0, 0, $targetWidth, $targetHeight, $transparent);
                }

                imagecopyresampled(
                    $canvas,
                    $source,
                    0,
                    0,
                    0,
                    0,
                    $targetWidth,
                    $targetHeight,
                    $width,
                    $height
                );

                ob_start();
                $encoded = imagewebp($canvas, null, $quality);
                $webpBytes = (string) ob_get_clean();

                if (! $encoded || $webpBytes === '') {
                    throw new RuntimeException('Failed to encode sanitized WebP image.');
                }

                return $webpBytes;
            } finally {
                imagedestroy($canvas);
            }
        } finally {
            imagedestroy($source);
        }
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
