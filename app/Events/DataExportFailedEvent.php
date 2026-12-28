<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Shared\Models\ExportJob;

class DataExportFailedEvent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly ExportJob $exportJob,
        public readonly string $errorMessage,
    ) {}
}
