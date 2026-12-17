<?php

namespace Modules\Payments\Services;

use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Actions\MatchBankTransfersAction;
use Modules\Payments\Models\Payment;
use Modules\Workspace\Models\Business;

class BankTransferMatcherService
{
    private const MAX_ENTRIES = 100;

    public function __construct(
        private readonly MatchBankTransfersAction $matchAction,
    ) {}

    /**
     * Parse a bank statement CSV or pasted credit alerts and score matches against open invoices
     * without requiring any external bank API.
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseAndMatch(Business $business, ?UploadedFile $csvFile, ?string $alertsText): array
    {
        $entries = [];

        if ($csvFile !== null) {
            $entries = array_merge($entries, $this->parseCsv($csvFile));
        }

        if ($alertsText !== null && trim($alertsText) !== '') {
            $entries = array_merge($entries, $this->parseAlertLines($alertsText));
        }

        if ($entries === []) {
            return [];
        }

        $openInvoices = $this->matchAction->openInvoicesForBusiness($business);

        $results = [];
        foreach (array_slice($entries, 0, self::MAX_ENTRIES) as $idx => $entry) {
            $match = $this->findBestInvoiceMatch($entry, $openInvoices);
            $results[] = [
                'row_key' => 'tx-'.($idx + 1),
                'amount_kobo' => $entry['amount_kobo'],
                'sender_account_number' => $entry['sender_account_number'],
                'sender_name' => $entry['sender_name'],
                'reference' => $entry['reference'],
                'narration' => $entry['narration'],
                'paid_at' => $entry['paid_at'],
                'match' => $match,
            ];
        }

        return $results;
    }

    /**
     * Confirm and record selected bank credit matches as verified payments (and optionally learn the sender account number).
     *
     * @param  array<int, array<string, mixed>>  $matches
     * @return array<int, Payment>
     */
    public function applyMatches(Business $business, User $actor, array $matches, ?string $ipAddress = null): array
    {
        return $this->matchAction->applyMatches($business, $actor, $matches, $ipAddress);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Invoice>  $openInvoices
     * @return array<string, mixed>|null
     */
    private function findBestInvoiceMatch(array $entry, $openInvoices): ?array
    {
        $bestInvoice = null;
        $bestScore = 0;
        $bestReasons = [];

        $entryAcct = $entry['sender_account_number'];
        $entryAmount = (int) $entry['amount_kobo'];
        $haystack = strtoupper(trim(($entry['narration'] ?? '').' '.($entry['reference'] ?? '').' '.($entry['sender_name'] ?? '')));

        foreach ($openInvoices as $invoice) {
            $score = 0;
            $reasons = [];

            $custAcct = preg_replace('/\D+/', '', (string) ($invoice->customer?->bank_account_number ?? ''));
            if ($entryAcct !== null && $custAcct !== '' && $entryAcct === $custAcct) {
                $score += 50;
                $reasons[] = "Account {$entryAcct} matches customer";
            }

            $invNumber = strtoupper((string) $invoice->invoice_number);
            if ($invNumber !== '' && str_contains($haystack, $invNumber)) {
                $score += 65;
                $reasons[] = "Invoice {$invNumber} in narration";
            }

            if ($entryAmount > 0 && $entryAmount === (int) $invoice->balance_kobo) {
                $score += 35;
                $reasons[] = 'Exact balance match';
            } elseif ($entryAmount > 0 && $entryAmount < (int) $invoice->balance_kobo && $score >= 50) {
                $score += 10;
                $reasons[] = 'Partial payment candidate';
            }

            $custNames = array_filter([
                strtoupper(trim((string) ($invoice->customer?->company_name ?? ''))),
                strtoupper(trim((string) ($invoice->customer?->name ?? ''))),
            ]);
            foreach ($custNames as $cname) {
                if (strlen($cname) >= 3 && str_contains($haystack, $cname)) {
                    $score += 20;
                    $reasons[] = 'Customer name matched';
                    break;
                }
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestInvoice = $invoice;
                $bestReasons = $reasons;
            }
        }

        if (! $bestInvoice || $bestScore < 35) {
            return null;
        }

        $confidence = $bestScore >= 75 ? 'high' : ($bestScore >= 50 ? 'medium' : 'low');

        return [
            'invoice_id' => $bestInvoice->uuid,
            'invoice_number' => $bestInvoice->invoice_number,
            'customer_id' => $bestInvoice->customer?->uuid,
            'customer_name' => $bestInvoice->customer?->company_name ?: ($bestInvoice->customer?->name ?? 'Customer'),
            'customer_account_number' => $bestInvoice->customer?->bank_account_number,
            'balance_kobo' => (int) $bestInvoice->balance_kobo,
            'score' => $bestScore,
            'confidence' => $confidence,
            'reasons' => $bestReasons,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseCsv(UploadedFile $file): array
    {
        $handle = fopen($file->getRealPath(), 'rb');
        if ($handle === false) {
            return [];
        }

        $entries = [];
        $headers = null;
        try {
            while (count($entries) < self::MAX_ENTRIES && ($row = fgetcsv($handle)) !== false) {
                if (! is_array($row) || count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }
                if ($headers === null) {
                    $headers = array_map(fn ($h) => strtolower(trim((string) $h)), array_slice($row, 0, 50));
                    continue;
                }

                $assoc = [];
                foreach ($headers as $i => $key) {
                    $assoc[$key] = trim((string) ($row[$i] ?? ''));
                }

                $creditRaw = $assoc['credit'] ?? $assoc['amount'] ?? $assoc['credit_amount'] ?? $assoc['inflow'] ?? '';
                $amountKobo = $this->parseAmountKobo($creditRaw);
                if ($amountKobo <= 0) {
                    continue;
                }

                $narration = $assoc['narration'] ?? $assoc['description'] ?? $assoc['remarks'] ?? $assoc['details'] ?? '';
                $acctRaw = $assoc['account_number'] ?? $assoc['sender_account'] ?? $assoc['originator_account'] ?? '';
                $acct = preg_replace('/\D+/', '', $acctRaw) ?: $this->extractAccountNumber($narration);

                $entries[] = [
                    'amount_kobo' => $amountKobo,
                    'sender_account_number' => $acct,
                    'sender_name' => $assoc['sender_name'] ?? $assoc['originator'] ?? $assoc['payer'] ?? null,
                    'reference' => $assoc['reference'] ?? $assoc['session_id'] ?? $assoc['ref'] ?? null,
                    'narration' => $narration,
                    'paid_at' => $this->parseDateString($assoc['date'] ?? $assoc['value_date'] ?? $assoc['trans_date'] ?? null),
                ];
            }
        } finally {
            fclose($handle);
        }

        return $entries;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function parseAlertLines(string $text): array
    {
        $entries = [];
        $lines = preg_split('/\r\n|\r|\n/', trim($text)) ?: [];

        foreach ($lines as $line) {
            if (count($entries) >= self::MAX_ENTRIES) {
                break;
            }
            $clean = trim($line);
            if ($clean === '') {
                continue;
            }

            $amountKobo = 0;
            if (preg_match('/(?:₦|NGN|Amt[:\s]*)\s*([\d,]+(?:\.\d{1,2})?)/i', $clean, $m)) {
                $amountKobo = $this->parseAmountKobo($m[1]);
            } elseif (preg_match('/\b([\d,]+\.\d{2})\b/', $clean, $m)) {
                $amountKobo = $this->parseAmountKobo($m[1]);
            }

            if ($amountKobo <= 0) {
                continue;
            }

            $acct = $this->extractAccountNumber($clean);
            $ref = null;
            if (preg_match('/\b(INV-[A-Z0-9\-]+)\b/i', $clean, $rm)) {
                $ref = strtoupper($rm[1]);
            } elseif (preg_match('/\bRef[:\s#]*([A-Z0-9\-]{4,32})/i', $clean, $rm)) {
                $ref = $rm[1];
            }

            $senderName = null;
            if (preg_match('/\bfrom\s+(?:\d{10}\s+)?([A-Za-z][A-Za-z0-9\s&\.\-]{2,40}?)(?=\s+(?:Ref|INV|on|at|\d{2}[\/\-])|$)/i', $clean, $sm)) {
                $senderName = trim($sm[1]);
            }

            $entries[] = [
                'amount_kobo' => $amountKobo,
                'sender_account_number' => $acct,
                'sender_name' => $senderName,
                'reference' => $ref,
                'narration' => Str::limit($clean, 250),
                'paid_at' => now()->toIso8601String(),
            ];
        }

        return $entries;
    }

    private function extractAccountNumber(string $text): ?string
    {
        // Match standard Nigerian 10-digit NUBAN account numbers
        if (preg_match('/\b(\d{10})\b/', $text, $m)) {
            return $m[1];
        }

        return null;
    }

    private function parseAmountKobo(string $raw): int
    {
        $clean = preg_replace('/[^\d.]/', '', str_replace(',', '', trim($raw))) ?? '';
        if ($clean === '' || ! is_numeric($clean)) {
            return 0;
        }

        return (int) round(((float) $clean) * 100);
    }

    private function parseDateString(?string $raw): string
    {
        if ($raw === null || trim($raw) === '') {
            return now()->toIso8601String();
        }
        try {
            return Carbon::parse(trim($raw))->toIso8601String();
        } catch (\Throwable) {
            return now()->toIso8601String();
        }
    }
}
