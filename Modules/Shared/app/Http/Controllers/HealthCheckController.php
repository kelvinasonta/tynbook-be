<?php

namespace Modules\Shared\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthCheckController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => 'ok',
            'cache' => 'ok',
        ];
        $healthy = true;

        try {
            DB::select('SELECT 1');
        } catch (Throwable) {
            $checks['database'] = 'error';
            $healthy = false;
        }

        try {
            $key = 'tynbook:health:ping';
            Cache::put($key, 'ok', 10);
            if (Cache::get($key) !== 'ok') {
                $checks['cache'] = 'error';
                $healthy = false;
            }
        } catch (Throwable) {
            $checks['cache'] = 'error';
            $healthy = false;
        }

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'timestamp' => now()->toIso8601String(),
            'checks' => $checks,
        ], $healthy ? 200 : 503);
    }
}
