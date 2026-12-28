<?php

namespace Modules\Notifications\Services;

use Carbon\Carbon;
use InvalidArgumentException;
use Modules\Invoicing\Models\Invoice;
use Modules\Notifications\Actions\HandleCustomerTransferProofAction;
use Modules\Shared\Contracts\PromiseToPayContract;
use Modules\Shared\Services\Money;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Workspace\Models\Business;
use Throwable;

class CustomerCollectionReplyService
{
    public const SESSION_STATE_TRANSFER_PROOF = 'awaiting_transfer_proof';

    public const SESSION_STATE_PROMISE_DATE = 'awaiting_promise_date';

    public const MAX_PROMISE_DEFERRALS = 2;

    public function __construct(
        private readonly MetaCloudApiClient $metaClient,
        private readonly HandleCustomerTransferProofAction $handleProof,
        private readonly ?PromiseToPayContract $recordPromise = null,
    ) {}

    /**
     * Handle customer interactive quick-reply or list actions prefixed with "chaser:".
     */
    public function handleInteractiveAction(
        ?Business $routeBusiness,
        string $fromE164,
        ?string $phoneNumberId,
        string $actionId,
    ): bool {
        if (! str_starts_with($actionId, 'chaser:')) {
            return false;
        }

        $parts = explode(':', $actionId);
        $verb = $parts[1] ?? '';
        $invoiceUuid = $parts[2] ?? '';
        $extra = $parts[3] ?? null;

        $invoice = $this->findAuthorizedInvoice($routeBusiness, $invoiceUuid);
        if (! $invoice || ! $invoice->business) {
            $this->metaClient->sendText(
                $routeBusiness,
                $fromE164,
                'We could not locate that invoice. Please check the payment link in your email or contact the business.',
                dispatchType: 'chaser',
            );

            return true;
        }

        $business = $invoice->business;

        if ($verb === 'pay') {
            $link = SecurityHelpers::resolveTrustedFrontendUrl()."/i/{$invoice->public_token}";
            $amt = Money::formatNaira((int) $invoice->balance_kobo);
            $this->metaClient->sendText(
                $business,
                $fromE164,
                "Pay *Invoice {$invoice->invoice_number}* ({$amt}) securely via {$business->name}:\n{$link}",
                dispatchType: 'chaser',
                relatedType: 'invoice',
                relatedId: $invoice->id,
            );

            return true;
        }

        if ($verb === 'proof') {
            if ($invoice->balance_kobo <= 0 || in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)) {
                $this->metaClient->sendText(
                    $business,
                    $fromE164,
                    "Invoice *{$invoice->invoice_number}* is already settled or closed. Thank you!",
                    dispatchType: 'chaser',
                    relatedType: 'invoice',
                    relatedId: $invoice->id,
                );

                return true;
            }

            $this->upsertCustomerSession(
                business: $business,
                fromE164: $fromE164,
                phoneNumberId: $phoneNumberId,
                state: self::SESSION_STATE_TRANSFER_PROOF,
                invoice: $invoice,
            );

            $amt = Money::formatNaira((int) $invoice->balance_kobo);
            $this->metaClient->sendText(
                $business,
                $fromE164,
                "Please reply with a photo or PDF of your bank transfer receipt for *Invoice {$invoice->invoice_number}* ({$amt}).",
                dispatchType: 'chaser',
                relatedType: 'invoice',
                relatedId: $invoice->id,
            );

            return true;
        }

        if ($verb === 'defer') {
            if ($invoice->balance_kobo <= 0 || in_array($invoice->status, [Invoice::STATUS_PAID, Invoice::STATUS_VOID], true)) {
                $this->metaClient->sendText(
                    $business,
                    $fromE164,
                    "Invoice *{$invoice->invoice_number}* has no outstanding balance.",
                    dispatchType: 'chaser',
                    relatedType: 'invoice',
                    relatedId: $invoice->id,
                );

                return true;
            }

            $this->upsertCustomerSession(
                business: $business,
                fromE164: $fromE164,
                phoneNumberId: $phoneNumberId,
                state: self::SESSION_STATE_PROMISE_DATE,
                invoice: $invoice,
            );

            $this->metaClient->sendInteractiveButtons(
                business: $business,
                toPhone: $fromE164,
                body: "When will you be able to pay *Invoice {$invoice->invoice_number}*? Reminders will pause until your promised date.",
                buttons: [
                    ['id' => "chaser:defer_pick:{$invoice->uuid}:3", 'title' => 'In 3 Days'],
                    ['id' => "chaser:defer_pick:{$invoice->uuid}:7", 'title' => 'In 7 Days'],
                    ['id' => "chaser:defer_pick:{$invoice->uuid}:custom", 'title' => 'Pick Another Date'],
                ],
                headerText: 'Promise to Pay',
                dispatchType: 'chaser',
                relatedType: 'invoice',
                relatedId: $invoice->id,
            );

            return true;
        }

        if ($verb === 'defer_pick') {
            if ($extra === 'custom') {
                $this->upsertCustomerSession(
                    business: $business,
                    fromE164: $fromE164,
                    phoneNumberId: $phoneNumberId,
                    state: self::SESSION_STATE_PROMISE_DATE,
                    invoice: $invoice,
                );
                $this->metaClient->sendText(
                    $business,
                    $fromE164,
                    "Reply with your exact promised payment date for *{$invoice->invoice_number}* (for example: `Friday`, `28 Dec`, or `2026-12-28`).",
                    dispatchType: 'chaser',
                    relatedType: 'invoice',
                    relatedId: $invoice->id,
                );

                return true;
            }

            $this->completePromiseRecording($business, $invoice, $fromE164, $phoneNumberId, (string) ($extra ?: '3'), 'Customer tapped WhatsApp quick pick');

            return true;
        }

        return false;
    }

    /**
     * Handle follow-up message (image/PDF receipt or date reply) in an active customer session.
     *
     * @param  array<string, mixed>  $message
     */
    public function handleActiveSessionMessage(
        string $fromE164,
        ?string $phoneNumberId,
        array $message,
    ): bool {
        $session = $this->findActiveCustomerSession($fromE164, $phoneNumberId);
        if (! $session) {
            return false;
        }

        $business = $session->business;
        $invoiceId = (int) ($session->context_json['invoice_id'] ?? 0);
        $invoice = $business && $invoiceId > 0
            ? Invoice::where('business_id', $business->id)->where('id', $invoiceId)->with(['customer', 'business'])->first()
            : null;

        if (! $business || ! $invoice) {
            $session->delete();

            return false;
        }

        $msgType = strtolower(trim((string) ($message['type'] ?? 'text')));
        $wamid = (string) ($message['id'] ?? '');

        if ($session->state === self::SESSION_STATE_TRANSFER_PROOF) {
            if (in_array($msgType, ['image', 'document'], true)) {
                $mediaObj = is_array($message[$msgType] ?? null) ? $message[$msgType] : [];
                $mediaId = trim((string) ($mediaObj['id'] ?? ''));
                $caption = isset($mediaObj['caption']) ? (string) $mediaObj['caption'] : null;

                if ($mediaId === '') {
                    $this->metaClient->sendText($business, $fromE164, 'Could not read that attachment. Please send a photo or PDF receipt.', dispatchType: 'chaser');

                    return true;
                }

                try {
                    $outcome = $this->handleProof->execute($business, $invoice, $mediaId, $wamid, $caption);
                    $session->delete();

                    $confirmMsg = $outcome['vault_quota_exceeded']
                        ? "Thank you! Your transfer claim for *{$invoice->invoice_number}* has been sent to {$business->name}'s finance team for review."
                        : "Receipt received for *{$invoice->invoice_number}*! {$business->name}'s finance team will confirm your payment shortly.";

                    $this->metaClient->sendText(
                        $business,
                        $fromE164,
                        $confirmMsg,
                        dispatchType: 'chaser',
                        relatedType: 'invoice',
                        relatedId: $invoice->id,
                    );
                } catch (Throwable $e) {
                    $this->metaClient->sendText(
                        $business,
                        $fromE164,
                        $e->getMessage() ?: 'Please send a valid JPEG, PNG, WebP, or PDF receipt (max 5 MB).',
                        dispatchType: 'chaser',
                        relatedType: 'invoice',
                        relatedId: $invoice->id,
                    );
                }

                return true;
            }

            if ($msgType === 'text' && in_array(strtolower(trim((string) ($message['text']['body'] ?? ''))), ['cancel', 'stop'], true)) {
                $session->delete();
                $this->metaClient->sendText($business, $fromE164, 'Upload cancelled.', dispatchType: 'chaser');

                return true;
            }

            $this->metaClient->sendText(
                $business,
                $fromE164,
                "Please attach a *photo or PDF* of your bank transfer receipt for Invoice *{$invoice->invoice_number}* (or reply `cancel`).",
                dispatchType: 'chaser',
                relatedType: 'invoice',
                relatedId: $invoice->id,
            );

            return true;
        }

        if ($session->state === self::SESSION_STATE_PROMISE_DATE) {
            $text = $msgType === 'text' ? trim((string) ($message['text']['body'] ?? '')) : '';
            if (in_array(strtolower($text), ['cancel', 'stop'], true)) {
                $session->delete();
                $this->metaClient->sendText($business, $fromE164, 'Request cancelled.', dispatchType: 'chaser');

                return true;
            }

            $this->completePromiseRecording($business, $invoice, $fromE164, $phoneNumberId, $text, 'Customer replied via WhatsApp reminder');

            return true;
        }

        return false;
    }

    private function completePromiseRecording(
        Business $business,
        Invoice $invoice,
        string $fromE164,
        ?string $phoneNumberId,
        string $rawInput,
        string $note,
    ): void {
        try {
            $updated = $this->recordPromise->execute($business, $invoice, $rawInput, $note);
            $this->findActiveCustomerSession($fromE164, $phoneNumberId)?->delete();

            $formattedDate = Carbon::parse((string) $updated->promised_pay_date)->format('D, M j, Y');
            $this->metaClient->sendText(
                $business,
                $fromE164,
                "Promise recorded! Automated reminders for *Invoice {$updated->invoice_number}* are paused until *{$formattedDate}*. Thank you for updating {$business->name}.",
                dispatchType: 'chaser',
                relatedType: 'invoice',
                relatedId: $invoice->id,
            );
        } catch (InvalidArgumentException $e) {
            $this->metaClient->sendText(
                $business,
                $fromE164,
                $e->getMessage(),
                dispatchType: 'chaser',
                relatedType: 'invoice',
                relatedId: $invoice->id,
            );
        }
    }

    private function findAuthorizedInvoice(?Business $routeBusiness, string $invoiceUuid): ?Invoice
    {
        if (trim($invoiceUuid) === '') {
            return null;
        }

        $query = Invoice::where('uuid', $invoiceUuid)->with(['customer', 'business']);
        if ($routeBusiness !== null) {
            $query->where('business_id', $routeBusiness->id);
        }

        return $query->first();
    }

    private function upsertCustomerSession(
        Business $business,
        string $fromE164,
        ?string $phoneNumberId,
        string $state,
        Invoice $invoice,
    ): mixed {
        if (! class_exists(\Modules\Assistant\Models\CopilotSession::class)) {
            return null;
        }
        $sessionClass = \Modules\Assistant\Models\CopilotSession::class;
        $phoneId = $phoneNumberId ?: 'default';
        $channelIdentifier = "{$fromE164}:{$phoneId}";

        return $sessionClass::updateOrCreate(
            [
                'channel' => $sessionClass::CHANNEL_WHATSAPP,
                'channel_identifier' => $channelIdentifier,
                'actor_type' => $sessionClass::ACTOR_CUSTOMER,
            ],
            [
                'phone' => $fromE164,
                'phone_number_id' => $phoneNumberId,
                'user_id' => null,
                'business_id' => $business->id,
                'state' => $state,
                'intent' => $state,
                'context_json' => [
                    'invoice_id' => $invoice->id,
                    'invoice_uuid' => $invoice->uuid,
                    'invoice_number' => $invoice->invoice_number,
                ],
                'expires_at' => now()->addMinutes(15),
            ]
        );
    }

    private function findActiveCustomerSession(string $fromE164, ?string $phoneNumberId): mixed
    {
        if (! class_exists(\Modules\Assistant\Models\CopilotSession::class)) {
            return null;
        }
        $sessionClass = \Modules\Assistant\Models\CopilotSession::class;
        $phoneId = $phoneNumberId ?: 'default';
        $session = $sessionClass::with('business')
            ->where('channel', $sessionClass::CHANNEL_WHATSAPP)
            ->where('channel_identifier', "{$fromE164}:{$phoneId}")
            ->where('actor_type', $sessionClass::ACTOR_CUSTOMER)
            ->first();

        if (! $session || $session->isExpired()) {
            $session?->delete();

            return null;
        }

        return $session;
    }
}
