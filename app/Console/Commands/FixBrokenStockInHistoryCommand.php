<?php

namespace App\Console\Commands;

use App\Models\Stock;
use App\Models\StockEntry;
use App\Models\StockMovement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class FixBrokenStockInHistoryCommand extends Command
{
    protected $signature = 'app:fix-broken-stock-in-history {--apply : Apply the fix (default is dry-run)}';

    protected $description = 'Rebuild missing per-item stock-in movements for broken StockEntry records without changing current stock quantities';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $brokenEntries = StockEntry::with(['items'])
            ->withCount('items')
            ->where('type', 'in')
            ->get()
            ->filter(function (StockEntry $entry): bool {
                $movementCount = StockMovement::query()
                    ->where('related_type', StockEntry::class)
                    ->where('related_id', $entry->id)
                    ->where('type', 'in')
                    ->count();

                return $entry->items_count > 1 && $movementCount < $entry->items_count;
            })
            ->values();

        if ($brokenEntries->isEmpty()) {
            $this->info('No broken stock-in entries found.');

            return self::SUCCESS;
        }

        $this->info(($apply ? 'APPLY' : 'DRY-RUN').': found '.$brokenEntries->count().' broken stock-in entr(y/ies).');
        $this->newLine();

        $affectedStockKeys = [];

        foreach ($brokenEntries as $entry) {
            $movementCount = StockMovement::query()
                ->where('related_type', StockEntry::class)
                ->where('related_id', $entry->id)
                ->where('type', 'in')
                ->count();

            $this->line("- Entry {$entry->id} | date={$entry->created_at} | location={$entry->location_id} | items={$entry->items_count} | in_movements={$movementCount}");

            foreach ($entry->items as $item) {
                $affectedStockKeys[$item->product_id.'|'.$entry->location_id] = [
                    'product_id' => $item->product_id,
                    'location_id' => $entry->location_id,
                ];
            }
        }

        $this->newLine();
        $this->info('Affected product/location pairs: '.count($affectedStockKeys));

        if (! $apply) {
            $this->newLine();
            $this->warn('Dry-run only. Re-run with --apply to rebuild movements and reconcile ledger (stocks.qty will NOT be changed).');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($brokenEntries, $affectedStockKeys): void {
            foreach ($brokenEntries as $entry) {
                $existingMovement = StockMovement::query()
                    ->where('related_type', StockEntry::class)
                    ->where('related_id', $entry->id)
                    ->where('type', 'in')
                    ->orderByDesc('created_at')
                    ->first();

                $movementTimestamp = $existingMovement?->created_at ?? $entry->created_at;
                $movementCreator = $existingMovement?->created_by ?? $entry->created_by;

                StockMovement::query()
                    ->where('related_type', StockEntry::class)
                    ->where('related_id', $entry->id)
                    ->where('type', 'in')
                    ->delete();

                foreach ($entry->items as $item) {
                    $movement = new StockMovement([
                        'product_id' => $item->product_id,
                        'location_id' => $entry->location_id,
                        'type' => 'in',
                        'quantity' => (int) $item->qty,
                        'unit_price' => (float) $item->unit_price,
                        'notes' => $entry->notes,
                        'related_type' => StockEntry::class,
                        'related_id' => $entry->id,
                    ]);
                    $movement->timestamps = false;
                    $movement->created_by = $movementCreator;
                    $movement->created_at = $movementTimestamp;
                    $movement->updated_at = $movementTimestamp;
                    $movement->save();
                }
            }

            // Reconcile ledger to current stocks.qty WITHOUT changing stocks.qty.
            foreach ($affectedStockKeys as $key) {
                $stock = Stock::query()
                    ->where('product_id', $key['product_id'])
                    ->where('location_id', $key['location_id'])
                    ->first();

                if (! $stock) {
                    continue;
                }

                $ledgerQty = (int) StockMovement::query()
                    ->where('product_id', $key['product_id'])
                    ->where('location_id', $key['location_id'])
                    ->sum('quantity');

                $diff = (int) $stock->qty - $ledgerQty;

                if ($diff === 0) {
                    continue;
                }

                $adjustment = new StockMovement([
                    'product_id' => $key['product_id'],
                    'location_id' => $key['location_id'],
                    'type' => 'adjustment',
                    'quantity' => $diff,
                    'notes' => 'Rekonsiliasi ledger setelah rebuild riwayat stok masuk (stok fisik/opname dipertahankan)',
                ]);
                $adjustment->save();
            }
        });

        $this->newLine();
        $this->info('Done. Stock-in history rebuilt and ledger reconciled. stocks.qty was NOT changed.');

        return self::SUCCESS;
    }
}
