<?php

namespace Modules\Documents\Services;

use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

class QrCodeService
{
    public function pngDataUri(string $payload, int $scale = 4): string
    {
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'scale' => $scale,
            'quietzoneSize' => 2,
        ]);

        return (new QRCode($options))->render($payload);
    }
}
