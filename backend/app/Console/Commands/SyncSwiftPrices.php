<?php

namespace App\Console\Commands;

use App\Services\SwiftPriceSync;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncSwiftPrices extends Command
{
    protected $signature = 'swift:sync-prices {--dry-run : Compare current prices without changing the catalog}';

    protected $description = 'Update existing imported car and transfer rates from the public AMD price feeds';

    public function handle(SwiftPriceSync $sync): int
    {
        $lock = Cache::lock('swift-prices:sync-lock', 180);
        if (! $lock->get()) {
            $this->warn('A price synchronization is already running.');

            return self::SUCCESS;
        }
        try {
            $stats = $sync->run((bool) $this->option('dry-run'));
            if (! $this->option('dry-run')) {
                Cache::forever('swift-prices:status', [...$stats, 'success' => true, 'checked_at' => now()->toIso8601String()]);
                Log::info('Swift catalog price synchronization completed', $stats);
            }
            $this->info(json_encode($stats, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            if (! $this->option('dry-run')) {
                $previous = Cache::get('swift-prices:status', []);
                Cache::forever('swift-prices:status', [...$previous, 'success' => false, 'failed_at' => now()->toIso8601String(), 'error' => $error->getMessage()]);
                Log::error('Swift catalog price synchronization failed; previous prices retained', ['exception' => $error]);
            }
            $this->error($error->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
