<?php

namespace Modules\Notifications\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Notifications\Models\WhatsAppPhoneRoute;
use Modules\Notifications\Services\WhatsAppCredentialResolver;
use Symfony\Component\HttpFoundation\Response;

class VerifyMetaSignature
{
    public function __construct(
        private readonly WhatsAppCredentialResolver $credentials,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $signature = trim((string) $request->header('X-Hub-Signature-256', ''));
        if ($signature === '' || ! str_starts_with($signature, 'sha256=')) {
            return response()->json(['message' => 'Missing or invalid Meta webhook signature.'], 401);
        }

        $phoneNumberId = trim((string) $request->input('entry.0.changes.0.value.metadata.phone_number_id', ''));
        $appSecret = $this->resolveAppSecret($phoneNumberId);

        if ($appSecret === '') {
            return response()->json(['message' => 'Meta webhook verification secret is not configured.'], 401);
        }

        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $appSecret);
        if (! hash_equals($expected, $signature)) {
            return response()->json(['message' => 'Meta webhook signature mismatch.'], 401);
        }

        return $next($request);
    }

    private function resolveAppSecret(string $phoneNumberId): string
    {
        if ($phoneNumberId !== '') {
            $route = WhatsAppPhoneRoute::with('business')
                ->where('phone_number_id', $phoneNumberId)
                ->where('is_active', true)
                ->first();

            if ($route && ! $route->is_platform_default && $route->business) {
                $businessSecret = trim((string) ($route->business->whatsapp_app_secret ?? ''));
                if ($businessSecret !== '') {
                    return $businessSecret;
                }
            }
        }

        $platform = $this->credentials->resolvePlatformWhatsApp();

        return trim((string) ($platform['app_secret'] ?? config('services.whatsapp.app_secret', '')));
    }
}
