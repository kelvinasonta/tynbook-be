<?php

namespace Modules\Notifications\Actions;

use Modules\Assistant\Models\CopilotSession;
use Modules\Auth\Models\User;
use Modules\Notifications\Models\WhatsAppVerificationOtp;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;

class UnlinkStaffWhatsAppAction
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function execute(User $user, ?Business $business, ?string $ipAddress = null): void
    {
        $oldPhone = $user->whatsapp_phone;

        $user->update([
            'whatsapp_phone' => null,
            'whatsapp_verified_at' => null,
            'whatsapp_active_business_id' => null,
        ]);

        WhatsAppVerificationOtp::where('user_id', $user->id)
            ->whereNull('verified_at')
            ->delete();

        CopilotSession::where('user_id', $user->id)
            ->where('channel', CopilotSession::CHANNEL_WHATSAPP)
            ->delete();

        if ($business && $oldPhone) {
            $this->audit->log($business, $user, 'account.whatsapp_unlinked', $user, [
                'previous_phone' => $oldPhone,
            ], $ipAddress);
        }
    }
}
