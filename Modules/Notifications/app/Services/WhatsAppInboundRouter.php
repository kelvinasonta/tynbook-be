<?php

namespace Modules\Notifications\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Auth\Models\User;
use Modules\Notifications\Actions\VerifyStaffOtpAction;
use Modules\Notifications\Models\WhatsAppPhoneRoute;
use Modules\Shared\Contracts\CopilotOrchestratorContract;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Support\PhoneNormalizer;
use Modules\Workspace\Models\Business;
use Throwable;

class WhatsAppInboundRouter
{
    public function __construct(
        private readonly ?CopilotOrchestratorContract $copilot,
        private readonly CustomerCollectionReplyService $customerCollections,
        private readonly MetaCloudApiClient $metaClient,
        private readonly AudioTranscriptionService $transcriber,
        private readonly VerifyStaffOtpAction $verifyOtp,
    ) {}

    /**
     * Route an inbound Meta Cloud API message object deterministically.
     *
     * @param  array<string, mixed>  $message
     */
    public function routeInboundMessage(?string $phoneNumberId, array $message): void
    {
        $fromRaw = trim((string) ($message['from'] ?? ''));
        $fromE164 = PhoneNormalizer::toE164($fromRaw);
        if ($fromE164 === '') {
            return;
        }

        $routeBusiness = $this->resolveRouteBusiness($phoneNumberId);
        $msgType = strtolower(trim((string) ($message['type'] ?? 'text')));
        $text = $msgType === 'text' ? trim((string) ($message['text']['body'] ?? '')) : null;
        $actionId = $this->extractInteractiveActionId($message);

        // Route two-way customer reminder interactions & active collection sessions first
        if ($actionId !== null && $this->customerCollections->handleInteractiveAction($routeBusiness, $fromE164, $phoneNumberId, $actionId)) {
            return;
        }

        if ($this->customerCollections->handleActiveSessionMessage($fromE164, $phoneNumberId, $message)) {
            return;
        }

        // One-step LINK <6-digit code> onboarding directly in WhatsApp
        if ($text !== null && preg_match('/^link\s+(\d{6})$/i', $text, $match)) {
            $linkedUser = $this->verifyOtp->verifyFromInboundPhone($fromE164, $match[1]);
            if ($linkedUser) {
                $brandName = PlatformBrand::name();
                $activeBiz = $routeBusiness ?? $linkedUser->activeBusiness();
                $this->metaClient->sendInteractiveButtons(
                    business: $activeBiz,
                    toPhone: $fromE164,
                    body: "Your WhatsApp is now verified for {$brandName} ({$linkedUser->name})."
                        .($activeBiz ? " Active workspace: {$activeBiz->name}." : ''),
                    buttons: [
                        ['id' => 'copilot:menu:pending', 'title' => 'Pending Invoices'],
                        ['id' => 'copilot:menu:overdue', 'title' => 'Overdue Alerts'],
                        ['id' => 'copilot:menu:quotes', 'title' => 'Open Quotes'],
                    ],
                    headerText: "{$brandName} Connected",
                    dispatchType: 'copilot',
                );

                return;
            }
        }

        // Resolve verified staff account by E.164 phone
        $staffUser = User::where('whatsapp_phone', $fromE164)
            ->whereNotNull('whatsapp_verified_at')
            ->first();

        if (! $staffUser || $staffUser->is_suspended) {
            // Rate-limit polite unlinked replies to max 1 per 24h per phone to prevent auto-responder loops
            $guardKey = 'wa:unlinked_reply:'.sha1($fromE164);
            if (Cache::add($guardKey, 1, 86400)) {
                $brandName = PlatformBrand::name();
                $this->metaClient->sendText(
                    business: $routeBusiness,
                    toPhone: $fromE164,
                    body: "This WhatsApp number is not linked to an active {$brandName} staff account. Log in to {$brandName} -> Account Settings -> Security to link your number.",
                    dispatchType: 'copilot',
                );
            }

            return;
        }

        // Per-staff inbound flood protection (30 messages/min)
        $staffBurstKey = "wa:staff_msg:{$staffUser->id}";
        if (RateLimiter::tooManyAttempts($staffBurstKey, 30)) {
            return;
        }
        RateLimiter::hit($staffBurstKey, 60);

        $business = $this->resolveStaffBusiness($staffUser, $routeBusiness);
        if ($actionId !== null && str_starts_with($actionId, 'brief:review_overdue:')) {
            $targetUuid = substr($actionId, strlen('brief:review_overdue:'));
            $briefOrg = Business::where('uuid', $targetUuid)->first();
            if ($briefOrg && $staffUser->belongsToBusiness($briefOrg->id) && ! $staffUser->isSuspendedInBusiness($briefOrg->id)) {
                $business = $briefOrg;
            }
            $actionId = 'copilot:menu:overdue';
        }

        if (! $business || in_array($business->status, ['suspended', 'archived', 'plan_locked'], true)) {
            $brandName = PlatformBrand::name();
            $this->metaClient->sendText(
                business: $routeBusiness,
                toPhone: $fromE164,
                body: "No active {$brandName} workspace is available for your account right now.",
                dispatchType: 'copilot',
            );

            return;
        }

        if (! (bool) config('features.copilot', false)) {
            $brandName = PlatformBrand::name();
            $this->metaClient->sendText(
                business: $business,
                toPhone: $fromE164,
                body: "{$brandName} Assistant is currently unavailable.",
                dispatchType: 'copilot',
            );

            return;
        }

        $sourceType = 'text';
        if ($msgType === 'audio') {
            $sourceType = 'voice';
            $mediaId = trim((string) ($message['audio']['id'] ?? ''));
            if ($mediaId === '') {
                return;
            }

            // Cap voice-note transcriptions to 10/hour per staff member
            $voiceLimitKey = "wa:staff_voice:{$staffUser->id}";
            if (RateLimiter::tooManyAttempts($voiceLimitKey, 10)) {
                $this->metaClient->sendText(
                    business: $business,
                    toPhone: $fromE164,
                    body: 'You have reached the hourly limit of 10 voice notes. Please type your request instead.',
                    dispatchType: 'copilot',
                );

                return;
            }
            RateLimiter::hit($voiceLimitKey, 3600);

            try {
                $text = $this->transcriber->transcribeWhatsAppVoiceNote($business, $mediaId);
            } catch (Throwable $e) {
                Log::warning('WhatsApp voice note transcription failed.', [
                    'user_id' => $staffUser->id,
                    'error' => $e->getMessage(),
                ]);
                $this->metaClient->sendText(
                    business: $business,
                    toPhone: $fromE164,
                    body: 'I could not transcribe that voice note cleanly. Please type your invoice or quote details instead.',
                    dispatchType: 'copilot',
                );

                return;
            }
        } elseif ($msgType !== 'text' && $msgType !== 'interactive') {
            $this->metaClient->sendText(
                business: $business,
                toPhone: $fromE164,
                body: 'Please send text or a voice note (for example: "Invoice Acme Ltd ₦150k for consulting") or type `menu`.',
                dispatchType: 'copilot',
            );

            return;
        }

        $copilot = $this->copilot
            ?? (app()->bound(CopilotOrchestratorContract::class) ? app(CopilotOrchestratorContract::class) : null);

        if (! $copilot) {
            $brandName = PlatformBrand::name();
            $this->metaClient->sendText(
                business: $business,
                toPhone: $fromE164,
                body: "{$brandName} Assistant is currently unavailable.",
                dispatchType: 'copilot',
            );

            return;
        }

        $response = $copilot->handleText(
            business: $business,
            user: $staffUser,
            text: (string) ($text ?? ''),
            channel: 'whatsapp',
            channelIdentifier: "{$fromE164}:".($phoneNumberId ?: 'default'),
            actionId: $actionId,
            phone: $fromE164,
            phoneNumberId: $phoneNumberId,
            sourceType: $sourceType,
        );
        $this->deliverResponse($business, $fromE164, $response);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function deliverResponse(Business $business, string $toPhone, array $response): void
    {
        $listItems = is_array($response['list_items'] ?? null) ? $response['list_items'] : [];
        $buttons = is_array($response['buttons'] ?? null) ? $response['buttons'] : [];
        $body = (string) ($response['text'] ?? '');

        if ($listItems !== []) {
            $listTitle = (string) ($response['list_title'] ?? 'Select Option');
            $this->metaClient->sendInteractiveList(
                business: $business,
                toPhone: $toPhone,
                body: $body,
                buttonLabel: $listTitle !== '' ? $listTitle : 'Select Option',
                sectionTitle: $listTitle !== '' ? $listTitle : 'Options',
                rows: $listItems,
                dispatchType: 'copilot',
            );

            return;
        }

        if ($buttons !== []) {
            $this->metaClient->sendInteractiveButtons(
                business: $business,
                toPhone: $toPhone,
                body: $body,
                buttons: $buttons,
                headerText: $response['header'] ?? null,
                footerText: $response['footer'] ?? null,
                dispatchType: 'copilot',
            );

            return;
        }

        $this->metaClient->sendText(
            business: $business,
            toPhone: $toPhone,
            body: $body,
            dispatchType: 'copilot',
        );
    }

    private function resolveRouteBusiness(?string $phoneNumberId): ?Business
    {
        $cleanId = trim((string) ($phoneNumberId ?? ''));
        if ($cleanId === '') {
            return null;
        }

        $route = WhatsAppPhoneRoute::with('business')
            ->where('phone_number_id', $cleanId)
            ->where('is_active', true)
            ->first();

        if ($route && ! $route->is_platform_default && $route->business) {
            return $route->business;
        }

        return null;
    }

    private function resolveStaffBusiness(User $user, ?Business $routeBusiness): ?Business
    {
        if ($routeBusiness !== null) {
            if ($user->belongsToBusiness($routeBusiness->id) && ! $user->isSuspendedInBusiness($routeBusiness->id)) {
                return $routeBusiness;
            }

            return null;
        }

        if ($user->whatsapp_active_business_id !== null) {
            $waBiz = Business::find($user->whatsapp_active_business_id);
            if ($waBiz && $user->belongsToBusiness($waBiz->id) && ! $user->isSuspendedInBusiness($waBiz->id)) {
                return $waBiz;
            }
        }

        return $user->activeBusiness();
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function extractInteractiveActionId(array $message): ?string
    {
        if (strtolower((string) ($message['type'] ?? '')) !== 'interactive') {
            return null;
        }

        $interactive = is_array($message['interactive'] ?? null) ? $message['interactive'] : [];
        $buttonId = $interactive['button_reply']['id'] ?? null;
        if (is_string($buttonId) && trim($buttonId) !== '') {
            return trim($buttonId);
        }

        $listId = $interactive['list_reply']['id'] ?? null;
        if (is_string($listId) && trim($listId) !== '') {
            return trim($listId);
        }

        return null;
    }
}
