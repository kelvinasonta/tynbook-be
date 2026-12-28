<?php

namespace Modules\Notifications\Actions;

use InvalidArgumentException;
use Modules\Auth\Models\User;
use Modules\Notifications\Data\SendCustomEmailData;
use Modules\Notifications\Services\EmailTemplateService;
use Modules\Shared\Services\AuditLogger;
use Modules\Workspace\Models\Business;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class SendCustomEmailAction
{
    public function __construct(
        private readonly EmailTemplateService $emailTemplates,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Resolve audience recipients, dispatch emails, and write the audit entry.
     *
     * @return array<string, mixed>
     */
    public function execute(
        Business $business,
        User $actor,
        SendCustomEmailData $data,
        ?string $ipAddress = null,
    ): array {
        $queries = $this->emailTemplates->queries();
        $recipients = [];

        if ($data->type === 'personal') {
            if ($data->audience === 'single_customer' || $data->customerId !== null) {
                $customer = $queries->findCustomerForBusiness($business, (string) $data->customerId);
                if (! $customer) {
                    throw new NotFoundHttpException('Customer not found in this workspace.');
                }
                if (empty($customer->email) || ! filter_var($customer->email, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Selected customer does not have a valid email address.');
                }
                $recipients[strtolower($customer->email)] = [
                    'email' => $customer->email,
                    'name' => $customer->name ?: ($customer->company_name ?: 'Valued Customer'),
                ];
            } else {
                $email = (string) ($data->recipientEmail ?? '');
                if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Please provide a valid recipient email address.');
                }
                $recipients[strtolower($email)] = [
                    'email' => $email,
                    'name' => $data->recipientName ?: 'Valued Customer',
                ];
            }
        } else {
            if ($data->audience === 'all_customers') {
                foreach ($queries->allEmailCustomersForBusiness($business) as $c) {
                    if (filter_var($c->email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[strtolower($c->email)] = [
                            'email' => $c->email,
                            'name' => $c->name ?: ($c->company_name ?: 'Valued Customer'),
                        ];
                    }
                }
            } elseif ($data->audience === 'selected_customers') {
                if ($data->customerIds === []) {
                    throw new InvalidArgumentException('Select at least one customer to send to.');
                }
                foreach ($queries->selectedCustomersForBusiness($business, $data->customerIds) as $c) {
                    if (! empty($c->email) && filter_var($c->email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[strtolower($c->email)] = [
                            'email' => $c->email,
                            'name' => $c->name ?: ($c->company_name ?: 'Valued Customer'),
                        ];
                    }
                }
            } else {
                foreach ($data->recipientEmails as $rawEmail) {
                    $email = trim($rawEmail);
                    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[strtolower($email)] = [
                            'email' => $email,
                            'name' => 'Valued Customer',
                        ];
                    }
                }
            }
        }

        if ($recipients === []) {
            throw new InvalidArgumentException('No valid recipient email addresses found for this selection.');
        }

        $slug = $data->type === 'promotional' ? 'promotional_mail' : 'personal_mail';
        $logs = [];
        $sentCount = 0;
        $failedCount = 0;

        foreach ($recipients as $recipient) {
            $log = $this->emailTemplates->sendCustom(
                toEmail: $recipient['email'],
                subjectTemplate: $data->subject,
                messageBody: $data->message,
                slug: $slug,
                variables: [
                    'customer_name' => $recipient['name'],
                    'business_name' => $business->name,
                ],
                businessId: $business->id,
                userId: $actor->id,
                recipientName: $recipient['name'],
            );
            $logs[] = $log;
            if ($log->status === 'sent') {
                $sentCount++;
            } else {
                $failedCount++;
            }
        }

        $this->audit->log($business, $actor, "email.{$data->type}_sent", $business, [
            'audience' => $data->audience,
            'total_recipients' => count($recipients),
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'subject' => $data->subject,
        ], $ipAddress);

        return [
            'status' => $failedCount === 0 ? 'sent' : ($sentCount > 0 ? 'partial' : 'failed'),
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'total' => count($recipients),
            'logs' => $logs,
        ];
    }
}
