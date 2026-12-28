<?php

namespace Modules\Workspace\Services;

use Modules\Shared\Models\AuditLog;
use Modules\Workspace\Models\Business;
use Modules\Customers\Models\Customer;
use Modules\Invoicing\Models\Invoice;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Receipt;
use Modules\Documents\Models\CompanyDocument;
use Modules\Finance\Models\Expense;
use Modules\Finance\Models\IncomeEntry;
use Modules\Auth\Models\User;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\PlatformBrand;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Shared\Support\SecurityHelpers;
use Modules\Shared\Support\SpreadsheetExporter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class DataExportService
{
    public function __construct(
        private readonly TenantDatabaseManager $tenancy,
        private readonly AuditLogger $audit,
    ) {}

    public function exportCustomersCsv(Business $business, User $actor, ?string $ip, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $this->audit->log($business, $actor, 'export.customers_csv', null, ['format' => $format], $ip);
        $base = PlatformBrand::slug()."-customers-{$business->id}-".now()->format('Y-m-d');

        return SpreadsheetExporter::downloadFromCsvWriter($base, 'Customers', $format, fn ($fp) => $this->writeCustomersCsv($fp, $business));
    }

    public function exportInvoicesCsv(Business $business, User $actor, ?string $ip, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $this->audit->log($business, $actor, 'export.invoices_csv', null, ['format' => $format], $ip);
        $base = PlatformBrand::slug()."-invoices-{$business->id}-".now()->format('Y-m-d');

        return SpreadsheetExporter::downloadFromCsvWriter($base, 'Invoices', $format, fn ($fp) => $this->writeInvoicesCsv($fp, $business));
    }

    public function exportTransactionsCsv(Business $business, User $actor, ?string $ip, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $this->audit->log($business, $actor, 'export.transactions_csv', null, ['format' => $format], $ip);
        $base = PlatformBrand::slug()."-transactions-{$business->id}-".now()->format('Y-m-d');

        return SpreadsheetExporter::downloadFromCsvWriter($base, 'Transactions', $format, fn ($fp) => $this->writeTransactionsCsv($fp, $business));
    }

    public function exportExpensesCsv(Business $business, User $actor, ?string $ip, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $this->audit->log($business, $actor, 'export.expenses_csv', null, ['format' => $format], $ip);
        $base = PlatformBrand::slug()."-expenses-{$business->id}-".now()->format('Y-m-d');

        return SpreadsheetExporter::downloadFromCsvWriter($base, 'Expenses', $format, fn ($fp) => $this->writeExpensesCsv($fp, $business));
    }

    public function exportFinancialReportCsv(Business $business, User $actor, ?string $ip, string $format = 'csv'): StreamedResponse|BinaryFileResponse
    {
        $this->audit->log($business, $actor, 'export.financial_report_csv', null, ['format' => $format], $ip);
        $base = PlatformBrand::slug()."-financial-statement-{$business->id}-".now()->format('Y-m-d');

        return SpreadsheetExporter::downloadFromCsvWriter($base, 'Financial Statement', $format, fn ($fp) => $this->writeFinancialReportCsv($fp, $business));
    }

    public function exportDocumentsZip(Business $business, User $actor, ?string $ip): BinaryFileResponse
    {
        $baseTmp = tempnam(sys_get_temp_dir(), 'tynbook_docs_');
        abort_if($baseTmp === false, 500, 'Unable to create document archive.');
        $tmpZip = $baseTmp.'.zip';
        @unlink($baseTmp);

        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpZip);
            abort(500, 'Unable to create document archive.');
        }

        $manifestCsv = fopen('php://temp', 'r+');
        fputcsv($manifestCsv, ['ID', 'Title', 'Folder', 'Filename', 'MIME Type', 'Size Bytes', 'Uploaded At']);

        $docsCount = 0;
        $added = 0;
        $expectedPrefix = "tenants/{$business->id}/documents/";

        $this->tenancy->runForBusiness($business, function () use ($manifestCsv, $zip, $expectedPrefix, &$docsCount, &$added): void {
            if (! Schema::connection('tenant')->hasTable('company_documents')) {
                return;
            }

            CompanyDocument::query()
                ->select(['id', 'title', 'folder', 'original_name', 'mime_type', 'size_bytes', 'storage_path', 'created_at'])
                ->orderBy('id')
                ->chunkById(200, function ($docs) use ($manifestCsv, $zip, $expectedPrefix, &$docsCount, &$added): void {
                    foreach ($docs as $doc) {
                        $docsCount++;
                        fputcsv($manifestCsv, [
                            $doc->id,
                            SecurityHelpers::sanitizeCsvCell($doc->title),
                            SecurityHelpers::sanitizeCsvCell($doc->folder),
                            SecurityHelpers::sanitizeCsvCell($doc->original_name),
                            $doc->mime_type,
                            $doc->size_bytes,
                            $doc->created_at?->toIso8601String(),
                        ]);

                        if (
                            ! empty($doc->storage_path)
                            && str_starts_with($doc->storage_path, $expectedPrefix)
                            && Storage::disk((string) config('filesystems.private_disk', 's3'))->exists($doc->storage_path)
                        ) {
                            $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $doc->original_name ?: "file-{$doc->id}");
                            $zipPath = "documents/{$doc->folder}/{$doc->id}_{$safeName}";
                            $zip->addFromString($zipPath, Storage::disk((string) config('filesystems.private_disk', 's3'))->get($doc->storage_path));
                            $added++;
                        }
                    }
                });
        });

        rewind($manifestCsv);
        $zip->addFromString('documents_manifest.csv', (string) stream_get_contents($manifestCsv));
        fclose($manifestCsv);
        $zip->close();

        $this->audit->log($business, $actor, 'export.documents_zip', null, [
            'documents_count' => $docsCount,
            'files_packaged' => $added,
        ], $ip);

        $downloadName = PlatformBrand::slug()."-company-documents-{$business->id}-".now()->format('Y-m-d').'.zip';

        return response()
            ->download($tmpZip, $downloadName, [
                'Content-Type' => 'application/zip',
                'X-Content-Type-Options' => 'nosniff',
            ])
            ->deleteFileAfterSend(true);
    }

    public function exportFullArchiveZip(Business $business, User $user, ?string $ip): BinaryFileResponse
    {
        $baseTmp = tempnam(sys_get_temp_dir(), 'tynbook_full_');
        abort_if($baseTmp === false, 500, 'Unable to create full export archive.');
        $tmpZip = $baseTmp.'.zip';
        @unlink($baseTmp);

        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpZip);
            abort(500, 'Unable to create full export archive.');
        }

        $tempArtifacts = [];
        $makeTemp = function (string $prefix) use (&$tempArtifacts): string {
            $path = tempnam(sys_get_temp_dir(), $prefix);
            abort_if($path === false, 500, 'Unable to allocate temporary export file.');
            $tempArtifacts[] = $path;

            return $path;
        };

        $orgData = [
            'exported_at' => now()->toIso8601String(),
            'exported_by' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'organization' => $business->toArray(),
            'roles' => $business->roles()->get()->toArray(),
            'team_members' => $business->users()->get(['users.id', 'users.name', 'users.email'])->toArray(),
            'document_templates' => $business->documentTemplates()->get()->toArray(),
            'catalog_items' => $business->catalogItems()->get()->toArray(),
            'recurring_invoices' => $business->recurringInvoices()->get()->toArray(),
        ];
        $zip->addFromString('organization.json', json_encode($orgData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');

        $csvWriters = [
            'csv/customers.csv' => fn ($fp) => $this->writeCustomersCsv($fp, $business),
            'csv/invoices.csv' => fn ($fp) => $this->writeInvoicesCsv($fp, $business),
            'csv/transactions.csv' => fn ($fp) => $this->writeTransactionsCsv($fp, $business),
            'csv/receipts.csv' => fn ($fp) => $this->writeReceiptsCsv($fp, $business),
            'csv/expenses.csv' => fn ($fp) => $this->writeExpensesCsv($fp, $business),
            'csv/financial_statement.csv' => fn ($fp) => $this->writeFinancialReportCsv($fp, $business),
            'csv/audit_logs.csv' => fn ($fp) => $this->writeAuditLogsCsv($fp, $business),
        ];
        foreach ($csvWriters as $zipName => $writer) {
            $csvTmp = $makeTemp('tynbook_csv_');
            $fp = fopen($csvTmp, 'w');
            if ($fp !== false) {
                $writer($fp);
                fclose($fp);
                $zip->addFile($csvTmp, $zipName);
            }
        }

        $this->tenancy->ensureProvisioned($business);
        $tenantJsonTmp = $makeTemp('tynbook_tenant_');
        $tenantTablesCount = 0;
        $docsCount = 0;

        $this->tenancy->runForBusiness($business, function () use ($business, $tenantJsonTmp, $zip, $makeTemp, &$tenantTablesCount, &$docsCount): void {
            $tables = $this->tenancy->listTables($business);
            $conn = DB::connection('tenant');
            $schema = Schema::connection('tenant');

            $fp = fopen($tenantJsonTmp, 'w');
            abort_if($fp === false, 500, 'Unable to stream tenant tables.');
            fwrite($fp, "{\n");
            $firstTable = true;

            foreach ($tables as $table) {
                if ($table === 'migrations') {
                    continue;
                }
                $tenantTablesCount++;
                if (! $firstTable) {
                    fwrite($fp, ",\n");
                }
                $firstTable = false;
                fwrite($fp, json_encode($table).': [');
                $firstRow = true;

                $writeRow = static function (object $row) use ($fp, &$firstRow): void {
                    if (! $firstRow) {
                        fwrite($fp, ',');
                    }
                    $firstRow = false;
                    fwrite($fp, json_encode($row, JSON_UNESCAPED_SLASHES) ?: '{}');
                };

                if ($schema->hasColumn($table, 'id')) {
                    $conn->table($table)->orderBy('id')->chunkById(200, function ($chunk) use ($writeRow): void {
                        foreach ($chunk as $row) {
                            $writeRow($row);
                        }
                    });
                } else {
                    foreach ($conn->table($table)->cursor() as $row) {
                        $writeRow($row);
                    }
                }
                fwrite($fp, ']');
            }
            fwrite($fp, "\n}\n");
            fclose($fp);

            if ($schema->hasTable('company_documents')) {
                $expectedPrefix = "tenants/{$business->id}/documents/";
                $privateDisk = Storage::disk((string) config('filesystems.private_disk', 's3'));
                $conn->table('company_documents')->orderBy('id')->chunkById(100, function ($docs) use ($zip, $makeTemp, $expectedPrefix, $privateDisk, &$docsCount): void {
                    foreach ($docs as $doc) {
                        $path = (string) ($doc->storage_path ?? '');
                        $orig = (string) ($doc->original_name ?? "doc-{$doc->id}");
                        $folder = (string) ($doc->folder ?? 'general');
                        if ($path !== '' && str_starts_with($path, $expectedPrefix) && $privateDisk->exists($path)) {
                            $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $orig);
                            $stream = $privateDisk->readStream($path);
                            if (is_resource($stream)) {
                                $docTmp = $makeTemp('tynbook_doc_');
                                $out = fopen($docTmp, 'w');
                                if ($out !== false) {
                                    stream_copy_to_stream($stream, $out);
                                    fclose($out);
                                    $zip->addFile($docTmp, "documents/{$folder}/{$doc->id}_{$safeName}");
                                    $docsCount++;
                                }
                                fclose($stream);
                            }
                        }
                    }
                });
            }
        });
        $zip->addFile($tenantJsonTmp, 'tenant_data/isolated_tables.json');

        if (! empty($business->logo_path) && Storage::disk((string) config('filesystems.public_disk', 's3'))->exists($business->logo_path)) {
            $ext = pathinfo($business->logo_path, PATHINFO_EXTENSION) ?: 'png';
            $zip->addFromString("branding/logo.{$ext}", Storage::disk((string) config('filesystems.public_disk', 's3'))->get($business->logo_path));
        }

        $brandName = PlatformBrand::name();
        $readme = implode("\n", [
            "{$brandName} Business OS — Complete Organization Data Export",
            '==========================================================',
            "Organization: {$business->name} (ID: {$business->id})",
            'Currency: '.($business->currency ?: 'NGN'),
            'Exported At: '.now()->toIso8601String(),
            "Exported By: {$user->name} <{$user->email}>",
            "Data Retention Policy: {$business->audit_retention_days} days",
            '',
            'Included Contents:',
            '- organization.json: Organization settings, roles, team, catalog, templates (secrets redacted)',
            '- csv/customers.csv, csv/invoices.csv, csv/transactions.csv, csv/receipts.csv',
            '- csv/expenses.csv, csv/financial_statement.csv, csv/audit_logs.csv',
            '- tenant_data/isolated_tables.json: All Business OS CRM, Finance, Inventory, Ops & Workflow records',
            "- documents/*: {$docsCount} uploaded file(s) from private document vault",
        ]);
        $zip->addFromString('README.txt', $readme);
        $zip->close();

        foreach ($tempArtifacts as $artifact) {
            @unlink($artifact);
        }

        $this->audit->log($business, $user, 'export.full_archive', $business, [
            'documents_packaged' => $docsCount,
            'tenant_tables_count' => $tenantTablesCount,
        ], $ip);

        $downloadName = PlatformBrand::slug()."-full-export-{$business->id}-".now()->format('Y-m-d').'.zip';

        return response()
            ->download($tmpZip, $downloadName, [
                'Content-Type' => 'application/zip',
                'X-Content-Type-Options' => 'nosniff',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * @param  callable(resource): void  $writer
     */
    private function streamCsv(string $filename, callable $writer): StreamedResponse
    {
        return response()->streamDownload(function () use ($writer): void {
            $fp = fopen('php://output', 'w');
            if ($fp === false) {
                return;
            }
            $writer($fp);
            fclose($fp);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  callable(resource): void  $writer
     */
    private function renderCsvToString(callable $writer): string
    {
        $fp = fopen('php://temp', 'r+');
        if ($fp === false) {
            return '';
        }
        $writer($fp);
        rewind($fp);
        $out = (string) stream_get_contents($fp);
        fclose($fp);

        return $out;
    }

    /**
     * @param  resource  $fp
     */
    private function writeCustomersCsv($fp, Business $business): void
    {
        fputcsv($fp, [
            'ID',
            'Name',
            'Company Name',
            'Email',
            'Phone',
            'TIN',
            'Address',
            'Credit Limit',
            'Payment Terms (Days)',
            'Created At',
        ]);

        Customer::where('business_id', $business->id)
            ->select(['id', 'name', 'company_name', 'email', 'phone', 'tin', 'address', 'credit_limit_kobo', 'payment_terms_days', 'created_at'])
            ->chunkById(200, function ($rows) use ($fp): void {
                foreach ($rows as $c) {
                    fputcsv($fp, [
                        $c->id,
                        SecurityHelpers::sanitizeCsvCell($c->name),
                        SecurityHelpers::sanitizeCsvCell($c->company_name),
                        SecurityHelpers::sanitizeCsvCell($c->email),
                        SecurityHelpers::sanitizeCsvCell($c->phone),
                        SecurityHelpers::sanitizeCsvCell($c->tin),
                        SecurityHelpers::sanitizeCsvCell($c->address),
                        number_format(((int) $c->credit_limit_kobo) / 100, 2, '.', ''),
                        $c->payment_terms_days,
                        $c->created_at?->toIso8601String(),
                    ]);
                }
            });
    }

    /**
     * @param  resource  $fp
     */
    private function writeInvoicesCsv($fp, Business $business): void
    {
        fputcsv($fp, [
            'Document Type',
            'Invoice Number',
            'Customer',
            'Issue Date',
            'Due Date',
            'Currency',
            'Subtotal',
            'VAT',
            'WHT',
            'Net Payable',
            'Paid',
            'Balance',
            'Status',
        ]);

        $currency = $business->currency ?: 'NGN';
        Invoice::where('business_id', $business->id)
            ->select([
                'id',
                'customer_id',
                'document_type',
                'invoice_number',
                'issue_date',
                'due_date',
                'subtotal_kobo',
                'vat_kobo',
                'wht_kobo',
                'net_payable_kobo',
                'early_discount_kobo',
                'late_fee_kobo',
                'paid_kobo',
                'status',
            ])
            ->with('customer:id,name,company_name')
            ->chunkById(200, function ($rows) use ($fp, $currency): void {
                foreach ($rows as $inv) {
                    fputcsv($fp, [
                        $inv->document_type,
                        SecurityHelpers::sanitizeCsvCell($inv->invoice_number),
                        SecurityHelpers::sanitizeCsvCell($inv->customer?->company_name ?: $inv->customer?->name),
                        optional($inv->issue_date)->toDateString() ?? (string) $inv->issue_date,
                        optional($inv->due_date)->toDateString() ?? (string) $inv->due_date,
                        $currency,
                        number_format(((int) $inv->subtotal_kobo) / 100, 2, '.', ''),
                        number_format(((int) $inv->vat_kobo) / 100, 2, '.', ''),
                        number_format(((int) $inv->wht_kobo) / 100, 2, '.', ''),
                        number_format(((int) $inv->net_payable_kobo) / 100, 2, '.', ''),
                        number_format(((int) $inv->paid_kobo) / 100, 2, '.', ''),
                        number_format(((int) $inv->balance_kobo) / 100, 2, '.', ''),
                        $inv->status,
                    ]);
                }
            });
    }

    /**
     * @param  resource  $fp
     */
    private function writeTransactionsCsv($fp, Business $business): void
    {
        fputcsv($fp, [
            'ID',
            'Paid At',
            'Invoice Number',
            'Customer',
            'Method',
            'Reference',
            'Payer Name',
            'Status',
            'Amount',
            'Currency',
            'Receipt Number',
        ]);

        $currency = $business->currency ?: 'NGN';
        Payment::where('business_id', $business->id)
            ->select(['id', 'invoice_id', 'customer_id', 'method', 'reference', 'payer_name', 'status', 'amount_kobo', 'paid_at', 'created_at'])
            ->with(['invoice:id,invoice_number', 'customer:id,name,company_name', 'receipt:id,payment_id,receipt_number'])
            ->chunkById(200, function ($rows) use ($fp, $currency): void {
                foreach ($rows as $p) {
                    fputcsv($fp, [
                        $p->id,
                        $p->paid_at?->toIso8601String() ?? $p->created_at?->toIso8601String(),
                        SecurityHelpers::sanitizeCsvCell($p->invoice?->invoice_number),
                        SecurityHelpers::sanitizeCsvCell($p->customer?->company_name ?: $p->customer?->name),
                        $p->method,
                        SecurityHelpers::sanitizeCsvCell($p->reference),
                        SecurityHelpers::sanitizeCsvCell($p->payer_name),
                        $p->status,
                        number_format(((int) $p->amount_kobo) / 100, 2, '.', ''),
                        $currency,
                        SecurityHelpers::sanitizeCsvCell($p->receipt?->receipt_number),
                    ]);
                }
            });
    }

    /**
     * @param  resource  $fp
     */
    private function writeReceiptsCsv($fp, Business $business): void
    {
        fputcsv($fp, ['ID', 'Receipt Number', 'Invoice ID', 'Payment ID', 'Amount', 'Currency', 'Issued At']);
        $currency = $business->currency ?: 'NGN';

        Receipt::where('business_id', $business->id)
            ->select(['id', 'receipt_number', 'invoice_id', 'payment_id', 'amount_paid_kobo', 'issued_at', 'created_at'])
            ->chunkById(200, function ($rows) use ($fp, $currency): void {
                foreach ($rows as $r) {
                    fputcsv($fp, [
                        $r->id,
                        SecurityHelpers::sanitizeCsvCell($r->receipt_number),
                        $r->invoice_id,
                        $r->payment_id,
                        number_format(((int) $r->amount_paid_kobo) / 100, 2, '.', ''),
                        $currency,
                        $r->issued_at?->toIso8601String() ?? $r->created_at?->toIso8601String(),
                    ]);
                }
            });
    }

    /**
     * @param  resource  $fp
     */
    private function writeExpensesCsv($fp, Business $business): void
    {
        $currency = $business->currency ?: 'NGN';
        fputcsv($fp, [
            'ID',
            'Expense Number',
            'Expense Date',
            'Title',
            'Category',
            'Vendor',
            'Payment Method',
            'Reference',
            'Status',
            'Amount',
            'Tax',
            'Currency',
        ]);

        $this->tenancy->runForBusiness($business, function () use ($fp, $currency): void {
            if (! Schema::connection('tenant')->hasTable('expenses')) {
                return;
            }

            Expense::query()
                ->select([
                    'id',
                    'expense_number',
                    'expense_date',
                    'title',
                    'category',
                    'vendor_name',
                    'payment_method',
                    'reference',
                    'status',
                    'amount_kobo',
                    'tax_kobo',
                ])
                ->chunkById(200, function ($expenses) use ($fp, $currency): void {
                    foreach ($expenses as $e) {
                        fputcsv($fp, [
                            $e->id,
                            SecurityHelpers::sanitizeCsvCell($e->expense_number),
                            optional($e->expense_date)->toDateString() ?? (string) $e->expense_date,
                            SecurityHelpers::sanitizeCsvCell($e->title),
                            SecurityHelpers::sanitizeCsvCell($e->category),
                            SecurityHelpers::sanitizeCsvCell($e->vendor_name),
                            $e->payment_method,
                            SecurityHelpers::sanitizeCsvCell($e->reference),
                            $e->status,
                            number_format(((int) $e->amount_kobo) / 100, 2, '.', ''),
                            number_format(((int) $e->tax_kobo) / 100, 2, '.', ''),
                            $currency,
                        ]);
                    }
                });
        });
    }

    /**
     * @param  resource  $fp
     */
    private function writeFinancialReportCsv($fp, Business $business): void
    {
        $currency = $business->currency ?: 'NGN';
        $invoicedTotalKobo = (int) Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->where('status', '!=', Invoice::STATUS_VOID)
            ->sum('net_payable_kobo');
        $collectedPaymentsKobo = (int) Payment::where('business_id', $business->id)
            ->where('status', Payment::STATUS_CONFIRMED)
            ->sum('amount_kobo');

        $effPayableExpr = '(CASE WHEN (COALESCE(net_payable_kobo, 0) - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) > 0 '
            .'THEN (COALESCE(net_payable_kobo, 0) - COALESCE(early_discount_kobo, 0) + COALESCE(late_fee_kobo, 0)) ELSE 0 END)';
        $balanceExpr = "(CASE WHEN ({$effPayableExpr} - COALESCE(paid_kobo, 0)) > 0 "
            ."THEN ({$effPayableExpr} - COALESCE(paid_kobo, 0)) ELSE 0 END)";

        $outstandingReceivablesKobo = (int) (Invoice::where('business_id', $business->id)
            ->where('document_type', Invoice::DOC_INVOICE)
            ->whereIn('status', [Invoice::STATUS_SENT, Invoice::STATUS_PARTIAL, Invoice::STATUS_OVERDUE])
            ->selectRaw("COALESCE(SUM({$balanceExpr}), 0) as total_balance_kobo")
            ->value('total_balance_kobo') ?? 0);

        [$otherIncomeKobo, $expensesTotalKobo] = $this->tenancy->runForBusiness($business, function (): array {
            $inc = Schema::connection('tenant')->hasTable('income_entries')
                ? (int) IncomeEntry::sum('amount_kobo')
                : 0;
            $exp = Schema::connection('tenant')->hasTable('expenses')
                ? (int) Expense::whereIn('status', [Expense::STATUS_APPROVED, Expense::STATUS_PAID])->sum('amount_kobo')
                : 0;

            return [$inc, $exp];
        });

        $grossCashInKobo = $collectedPaymentsKobo + $otherIncomeKobo;
        $netCashflowKobo = $grossCashInKobo - $expensesTotalKobo;

        fputcsv($fp, [PlatformBrand::name().' Financial Statement Summary', $business->name, now()->toDateString(), $currency]);
        fputcsv($fp, ['Metric', 'Amount', 'Currency']);
        fputcsv($fp, ['Total Invoiced Revenue (Net Payable)', number_format($invoicedTotalKobo / 100, 2, '.', ''), $currency]);
        fputcsv($fp, ['Confirmed Invoice Collections', number_format($collectedPaymentsKobo / 100, 2, '.', ''), $currency]);
        fputcsv($fp, ['Other Recorded Operating Income', number_format($otherIncomeKobo / 100, 2, '.', ''), $currency]);
        fputcsv($fp, ['Total Cash Inflow', number_format($grossCashInKobo / 100, 2, '.', ''), $currency]);
        fputcsv($fp, ['Approved & Paid Expenses', number_format($expensesTotalKobo / 100, 2, '.', ''), $currency]);
        fputcsv($fp, ['Net Operating Cashflow', number_format($netCashflowKobo / 100, 2, '.', ''), $currency]);
        fputcsv($fp, ['Outstanding Accounts Receivable', number_format($outstandingReceivablesKobo / 100, 2, '.', ''), $currency]);
    }

    /**
     * @param  resource  $fp
     */
    private function writeAuditLogsCsv($fp, Business $business): void
    {
        fputcsv($fp, ['ID', 'Timestamp', 'Actor', 'Actor Email', 'Action', 'Subject Type', 'Subject ID', 'IP Address', 'Details']);

        AuditLog::where('business_id', $business->id)
            ->select(['id', 'user_id', 'action', 'subject_type', 'subject_id', 'ip_address', 'metadata', 'created_at'])
            ->with('user:id,name,email')
            ->chunkById(200, function ($rows) use ($fp): void {
                foreach ($rows as $log) {
                    fputcsv($fp, [
                        $log->id,
                        $log->created_at?->toIso8601String(),
                        SecurityHelpers::sanitizeCsvCell($log->user?->name ?? ($log->metadata['actor_name'] ?? 'System')),
                        SecurityHelpers::sanitizeCsvCell($log->user?->email ?? ($log->metadata['actor_email'] ?? '')),
                        SecurityHelpers::sanitizeCsvCell($log->action),
                        SecurityHelpers::sanitizeCsvCell($log->subject_type),
                        $log->subject_id,
                        SecurityHelpers::sanitizeCsvCell($log->ip_address),
                        SecurityHelpers::sanitizeCsvCell(json_encode($log->metadata ?? [])),
                    ]);
                }
            });
    }
}
