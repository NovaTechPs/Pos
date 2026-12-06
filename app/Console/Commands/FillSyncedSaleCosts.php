<?php

namespace App\Console\Commands;

use App\Models\BranchSyncOperation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

#[Signature('orders:fill-synced-costs
    {--tenant= : Only this store}
    {--fix : Save the costs instead of only listing them}')]
#[Description('List, and optionally correct, sale lines synced from a branch device with a cost of zero for a product that has a cost.')]
class FillSyncedSaleCosts extends Command
{
    /**
     * A device whose local catalog had no cost for a product sent its sales with cost 0, so the
     * reports counted the whole price as profit. Only sold lines of synced sales are touched:
     * returns keep their cost, and sales made on the web are not synced, so they stay as they are.
     * Every change is written to the log with the order, product and new cost.
     */
    public function handle(): int
    {
        $syncUuids = [];
        BranchSyncOperation::query()->where('operation_type', 'sale.upsert')
            ->when($this->option('tenant'), fn ($query, $tenantId) => $query->where('tenant_id', $tenantId))
            ->select(['id', 'payload'])->orderBy('id')->each(function (BranchSyncOperation $operation) use (&$syncUuids): void {
                $uuid = $operation->payload['order']['sync_uuid'] ?? null;
                if (is_string($uuid) && $uuid !== '') {
                    $syncUuids[$uuid] = true;
                }
            });

        $lines = 0;
        $orders = 0;
        foreach (array_chunk(array_keys($syncUuids), 500) as $chunk) {
            Order::withTrashed()->whereIn('sync_uuid', $chunk)->orderBy('id')->each(function (Order $order) use (&$lines, &$orders): void {
                $changed = DB::transaction(fn (): int => $this->fillOrder($order));
                if ($changed > 0) {
                    $lines += $changed;
                    $orders++;
                }
            });
        }

        $this->info(sprintf('%d sale lines in %d invoices %s.', $lines, $orders, $this->option('fix') ? 'corrected' : 'to correct'));

        return self::SUCCESS;
    }

    private function fillOrder(Order $order): int
    {
        $items = OrderItem::query()->where('order_id', $order->id)->where('quantity', '>', 0)->where('cost_price', '<=', 0)
            ->lockForUpdate()->get();
        $added = 0.0;
        $changed = 0;
        foreach ($items as $item) {
            $cost = (float) Product::withTrashed()->where('tenant_id', $order->tenant_id)->whereKey($item->product_id)->value('cost_price');
            if ($cost <= 0) {
                continue;
            }
            $totalCost = round($cost * (float) $item->quantity, 2);
            $line = sprintf('Store %d · invoice %s (#%d) · product #%d: cost 0 → %.2f, line cost %.2f',
                $order->tenant_id, $order->invoice_number, $order->id, $item->product_id, $cost, $totalCost);
            $this->line($line);
            if ($this->option('fix')) {
                $item->forceFill(['cost_price' => $cost, 'total_cost' => $totalCost])->save();
                Log::info('Synced sale cost filled: '.$line);
            }
            $added += $totalCost;
            $changed++;
        }
        if ($changed > 0 && $this->option('fix')) {
            $order->forceFill([
                'total_cost' => round((float) $order->total_cost + $added, 2),
                'total_profit' => round((float) $order->total_profit - $added, 2),
            ])->save();
        }

        return $changed;
    }
}
