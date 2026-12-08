<?php

namespace Modules\Shared\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

abstract class DomainException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        string $message,
        public readonly int $statusCode = 422,
        public readonly string $errorCode = 'DOMAIN_ERROR',
        public readonly array $meta = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return array_merge([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
        ], $this->meta);
    }

    public function report(): void
    {
        $level = $this->statusCode >= 500 ? 'error' : 'warning';

        Log::{$level}($this->getMessage(), [
            'exception' => static::class,
            'error_code' => $this->errorCode,
            'status_code' => $this->statusCode,
            'meta' => $this->meta,
        ]);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json($this->toPayload(), $this->statusCode);
    }
}
