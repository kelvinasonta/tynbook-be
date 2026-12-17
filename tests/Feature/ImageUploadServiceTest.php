<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Modules\Shared\Services\ImageUploadService;
use Tests\TestCase;

class ImageUploadServiceTest extends TestCase
{
    public function test_converts_valid_png_to_webp_and_uploads_to_s3(): void
    {
        Storage::fake('s3');

        $tmpFile = tempnam(sys_get_temp_dir(), 'img_').'.png';
        $im = imagecreatetruecolor(200, 100);
        $green = imagecolorallocate($im, 11, 93, 56);
        imagefilledrectangle($im, 0, 0, 199, 99, $green);
        imagepng($im, $tmpFile);
        imagedestroy($im);

        $uploaded = new UploadedFile($tmpFile, 'company-logo.png', 'image/png', null, true);

        $service = app(ImageUploadService::class);
        $path = $service->store($uploaded, 'organization-logos/1', 's3');

        $this->assertStringEndsWith('.webp', $path);
        $this->assertStringStartsWith('organization-logos/1/', $path);
        Storage::disk('s3')->assertExists($path);

        $bytes = Storage::disk('s3')->get($path);
        $this->assertStringStartsWith('RIFF', $bytes);
        $this->assertStringContainsString('WEBP', substr($bytes, 0, 16));

        @unlink($tmpFile);
    }

    public function test_rejects_spoofed_extension_and_non_image_payload(): void
    {
        Storage::fake('s3');

        $tmpFile = tempnam(sys_get_temp_dir(), 'bad_').'.png';
        file_put_contents($tmpFile, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

        $uploaded = new UploadedFile($tmpFile, 'evil.png', 'image/png', null, true);
        $service = app(ImageUploadService::class);

        $this->expectException(InvalidArgumentException::class);
        try {
            $service->store($uploaded, 'organization-logos/1', 's3');
        } finally {
            @unlink($tmpFile);
        }
    }

    public function test_store_many_enforces_required_image_count(): void
    {
        Storage::fake('s3');

        $service = app(ImageUploadService::class);

        $this->expectException(InvalidArgumentException::class);
        $service->storeMany([], 'receipts', 1, 3, 's3');
    }
}
