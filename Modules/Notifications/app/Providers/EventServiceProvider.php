<?php

namespace Modules\Notifications\Providers;

use App\Events\DataExportCompletedEvent;
use App\Events\DataExportFailedEvent;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Mail\Events\MessageSent;
use Modules\Auth\Events\AccountStatusChangedEvent;
use Modules\Auth\Events\EmailVerifiedEvent;
use Modules\Auth\Events\TwoFactorChangedEvent;
use Modules\Documents\Events\SupportTicketCreatedEvent;
use Modules\Documents\Events\SupportTicketRepliedEvent;
use Modules\Finance\Events\ExpenseDecidedEvent;
use Modules\Invoicing\Events\InvoicePaidEvent;
use Modules\Invoicing\Events\InvoiceVoidedEvent;
use Modules\Invoicing\Events\PromiseToPayBroken;
use Modules\Invoicing\Events\PromiseToPayRecorded;
use Modules\Invoicing\Events\QuoteRespondedEvent;
use Modules\Invoicing\Listeners\UpdateCustomerPayerProfileListener;
use Modules\Notifications\Listeners\MarkEmailLogSentListener;
use Modules\Notifications\Listeners\SendAuthLifecycleEmailListener;
use Modules\Notifications\Listeners\SendBillingLifecycleEmailListener;
use Modules\Notifications\Listeners\SendCustomerCollectionAlertListener;
use Modules\Notifications\Listeners\SendSubscriptionLifecycleEmailListener;
use Modules\Notifications\Listeners\SendSupportAndExportEmailListener;
use Modules\Notifications\Listeners\SendWorkspaceLifecycleEmailListener;
use Modules\Payments\Events\PartialPaymentRecordedEvent;
use Modules\Payments\Events\PaymentRejectedEvent;
use Modules\Payments\Events\TransferProofSubmittedEvent;
use Modules\Payments\Events\WhatsAppTransferProofReceived;
use Modules\Subscription\Events\SubscriptionActivatedEvent;
use Modules\Subscription\Events\SubscriptionCancelledEvent;
use Modules\Subscription\Events\SubscriptionDowngradedEvent;
use Modules\Subscription\Events\SubscriptionPaymentFailedEvent;
use Modules\Subscription\Events\SubscriptionTrialEndingEvent;
use Modules\Workspace\Events\ApprovalDecidedEvent;
use Modules\Workspace\Events\ApprovalStagePendingEvent;
use Modules\Workspace\Events\TeamInvitationAcceptedEvent;
use Modules\Workspace\Events\TeamMemberUpdatedEvent;
use Modules\Workspace\Events\WorkflowEmailRequestedEvent;

class EventServiceProvider extends ServiceProvider
{
    /**
     * Central registry of all Email Events -> Listeners.
     * Each event triggers its listener here before any email is queued.
     *
     * @var array<string, array<int, string>>
     */
    protected $listen = [
        MessageSent::class => [
            MarkEmailLogSentListener::class,
        ],

        // Auth lifecycle emails
        EmailVerifiedEvent::class => [
            SendAuthLifecycleEmailListener::class . '@handleEmailVerified',
        ],
        TwoFactorChangedEvent::class => [
            SendAuthLifecycleEmailListener::class . '@handleTwoFactorChanged',
        ],
        AccountStatusChangedEvent::class => [
            SendAuthLifecycleEmailListener::class . '@handleAccountStatusChanged',
        ],

        // Workspace & Team emails
        ApprovalStagePendingEvent::class => [
            SendWorkspaceLifecycleEmailListener::class . '@handleApprovalStagePending',
        ],
        ApprovalDecidedEvent::class => [
            SendWorkspaceLifecycleEmailListener::class . '@handleApprovalDecided',
        ],
        TeamInvitationAcceptedEvent::class => [
            SendWorkspaceLifecycleEmailListener::class . '@handleTeamInvitationAccepted',
        ],
        TeamMemberUpdatedEvent::class => [
            SendWorkspaceLifecycleEmailListener::class . '@handleTeamMemberUpdated',
        ],
        WorkflowEmailRequestedEvent::class => [
            SendWorkspaceLifecycleEmailListener::class . '@handleWorkflowEmailRequested',
        ],

        // Billing, Invoicing, Payments & Finance emails
        TransferProofSubmittedEvent::class => [
            SendBillingLifecycleEmailListener::class . '@handleTransferProofSubmitted',
        ],
        PaymentRejectedEvent::class => [
            SendBillingLifecycleEmailListener::class . '@handlePaymentRejected',
        ],
        PartialPaymentRecordedEvent::class => [
            SendBillingLifecycleEmailListener::class . '@handlePartialPaymentRecorded',
        ],
        InvoiceVoidedEvent::class => [
            SendBillingLifecycleEmailListener::class . '@handleInvoiceVoided',
        ],
        QuoteRespondedEvent::class => [
            SendBillingLifecycleEmailListener::class . '@handleQuoteResponded',
        ],
        ExpenseDecidedEvent::class => [
            SendBillingLifecycleEmailListener::class . '@handleExpenseDecided',
        ],

        // Subscription emails
        SubscriptionActivatedEvent::class => [
            SendSubscriptionLifecycleEmailListener::class . '@handleActivated',
        ],
        SubscriptionPaymentFailedEvent::class => [
            SendSubscriptionLifecycleEmailListener::class . '@handlePaymentFailed',
        ],
        SubscriptionCancelledEvent::class => [
            SendSubscriptionLifecycleEmailListener::class . '@handleCancelled',
        ],
        SubscriptionDowngradedEvent::class => [
            SendSubscriptionLifecycleEmailListener::class . '@handleDowngraded',
        ],
        SubscriptionTrialEndingEvent::class => [
            SendSubscriptionLifecycleEmailListener::class . '@handleTrialEnding',
        ],

        // Support & Data Export emails
        SupportTicketCreatedEvent::class => [
            SendSupportAndExportEmailListener::class . '@handleSupportTicketCreated',
        ],
        SupportTicketRepliedEvent::class => [
            SendSupportAndExportEmailListener::class . '@handleSupportTicketReplied',
        ],
        DataExportCompletedEvent::class => [
            SendSupportAndExportEmailListener::class . '@handleExportCompleted',
        ],
        DataExportFailedEvent::class => [
            SendSupportAndExportEmailListener::class . '@handleExportFailed',
        ],

        // Interactive Customer Collections & Promise-to-Pay
        PromiseToPayRecorded::class => [
            SendCustomerCollectionAlertListener::class . '@handlePromiseRecorded',
        ],
        PromiseToPayBroken::class => [
            SendCustomerCollectionAlertListener::class . '@handlePromiseBroken',
            UpdateCustomerPayerProfileListener::class . '@handlePromiseBroken',
        ],
        InvoicePaidEvent::class => [
            UpdateCustomerPayerProfileListener::class . '@handleInvoicePaid',
        ],
        WhatsAppTransferProofReceived::class => [
            SendCustomerCollectionAlertListener::class . '@handleTransferProofReceived',
        ],
    ];

    /**
     * Keep Laravel's email verification listener from being registered once more for this module.
     */
    protected function configureEmailVerification(): void {}
}
