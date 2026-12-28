<?php

namespace Modules\Workspace\Console\Commands;

use Illuminate\Console\Command;
use Modules\Notifications\Models\InAppNotification;
use Modules\Finance\Services\LedgerIntelligenceService;
use Modules\Shared\Services\Tenancy\TenantDatabaseManager;
use Modules\Workspace\Models\Business;

class SendMorningLedgerDigestCommand extends Command
{
    protected $signature = 'workspace:morning-ledger-digest {--business_id= : Limit digest to a single business ID}';

    protected $description = 'Dispatch daily proactive ledger intelligence digests to workspace owners.';

    public function handle(
        LedgerIntelligenceService $ledgerIntelligence,
        TenantDatabaseManager $tenancy,
    ): int {
        $query = Business::query()->whereNotNull('owner_id');
        if ($businessId = $this->option('business_id')) {
            $query->where('id', (int) $businessId);
        }

        $sentCount = 0;

        $query->chunkById(50, function ($businesses) use ($ledgerIntelligence, $tenancy, &$sentCount): void {
            foreach ($businesses as $business) {
                $tenancy->ensureProvisioned($business);

                $insights = $ledgerIntelligence->getProactiveInsights($business);
                if ($insights === []) {
                    continue;
                }

                $alreadySentToday = InAppNotification::where('user_id', (int) $business->owner_id)
                    ->where('type', 'ledger.morning_digest')
                    ->whereDate('created_at', now()->toDateString())
                    ->exists();

                if ($alreadySentToday) {
                    continue;
                }

                $topTitles = array_map(fn (array $item): string => (string) $item['title'], array_slice($insights, 0, 3));
                $highestSeverity = collect($insights)->contains('severity', 'high') ? 'warning' : 'info';

                InAppNotification::create([
                    'user_id' => (int) $business->owner_id,
                    'type' => 'ledger.morning_digest',
                    'title' => "Morning Ledger Digest · {$business->name}",
                    'body' => implode(' · ', $topTitles),
                    'severity' => $highestSeverity,
                    'action_url' => (string) ($insights[0]['route'] ?? '/'),
                    'metadata' => [
                        'insights_count' => count($insights),
                        'insights' => $insights,
                    ],
                ]);

                $sentCount++;
            }
        });

        $this->info("Dispatched {$sentCount} morning ledger digest(s).");

        return self::SUCCESS;
    }
}
