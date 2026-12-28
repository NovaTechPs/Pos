<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\TenantSetting;
use App\Services\BranchSyncCredentials;
use App\Services\DeviceRecords;
use App\Services\LocalCatalogStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

class PullBranchSyncCatalog extends Command
{
    protected $signature = 'branch-sync:pull';

    /** The cashier's screen writes to the same local database, so a page that met a lock is stored again. */
    private const LOCK_ATTEMPTS = 5;

    protected $description = 'Download central products, barcodes, prices and customers for offline sales.';

    public function handle(BranchSyncCredentials $credentials): int
    {
        if (config('branch-sync.mode') !== 'edge') {
            $this->error('Catalog synchronization is available only in edge mode.');

            return self::FAILURE;
        }
        $connections = $credentials->all();
        if ($connections === []) {
            $this->error('Sign in online with an employee account to prepare branch synchronization.');

            return self::FAILURE;
        }
        $result = self::SUCCESS;
        foreach ($connections as $connection) {
            if ($this->pullForBranch($connection) !== self::SUCCESS) {
                $result = self::FAILURE;
            }
        }

        return $result;
    }

    /** @param array{tenant_id: int, branch_id: int, token: string} $connection */
    private function pullForBranch(array $connection): int
    {
        $serverUrl = rtrim((string) config('branch-sync.server_url'), '/');
        $token = $connection['token'];
        $tenantId = $connection['tenant_id'];
        $branchId = $connection['branch_id'];

        if (config('branch-sync.mode') !== 'edge' || parse_url($serverUrl, PHP_URL_SCHEME) !== 'https'
            || $token === '' || ! Branch::query()->where('tenant_id', $tenantId)->whereKey($branchId)->exists()) {
            $this->error('Configure edge mode, HTTPS server URL, token and an existing local tenant/branch with matching central IDs.');

            return self::FAILURE;
        }

        try {
            foreach (['products', 'customers'] as $entity) {
                $after = 0;
                do {
                    $response = Http::acceptJson()->withToken($token)->connectTimeout(3)->timeout(20)
                        ->get($serverUrl.'/api/branch-sync/catalog', ['entity' => $entity, 'after' => $after])->throw();
                    $page = $response->json();
                    Validator::make($page, [
                        'tenant_id' => ['required', 'integer', 'in:'.$tenantId],
                        'branch_id' => ['required', 'integer', 'in:'.$branchId],
                        'rows' => ['present', 'array', 'max:100'],
                        'rows.*.id' => ['required', 'integer', 'min:1'],
                        'rows.*.tenant_id' => ['required', 'integer', 'in:'.$tenantId],
                        'rows.*.name' => ['required', 'string', 'max:255'],
                        'next' => ['present', 'nullable', 'integer', 'gt:'.$after],
                        'categories' => ['present', 'array'],
                        'barcodes' => ['present', 'array'],
                        'prices' => ['present', 'array'],
                        'offers' => ['sometimes', 'array'],
                        'settings' => ['sometimes', 'array:allow_negative_stock,unified_stock,merge_similar_products'],
                        'settings.*' => ['boolean'],
                    ])->validate();
                    DB::transaction(function () use ($page, $entity, $tenantId, $branchId): void {
                        foreach ($page['settings'] ?? [] as $key => $value) {
                            TenantSetting::setBool($tenantId, $key, (bool) $value);
                        }
                        foreach ($page['categories'] as $category) {
                            $this->storeRow('categories', $category, $tenantId);
                        }
                        foreach ($page['rows'] as $row) {
                            if ($entity === 'customers' && ($row['branch_id'] ?? null) !== null && (int) $row['branch_id'] !== $branchId) {
                                throw new RuntimeException('Customer belongs to another branch.');
                            }
                            $this->storeRow($entity === 'products' ? 'products' : 'parties', $row, $tenantId,
                                $entity === 'customers' ? ['current_balance', 'opening_balance'] : []);
                        }
                        if ($entity === 'products') {
                            $productIds = array_column($page['rows'], 'id');
                            DB::table('product_barcodes')->where('tenant_id', $tenantId)->whereIn('product_id', $productIds)->delete();
                            foreach ($page['barcodes'] as $barcode) {
                                if (! in_array($barcode['product_id'], $productIds, true)) {
                                    throw new RuntimeException('Unexpected barcode product.');
                                }
                                $this->storeRow('product_barcodes', $barcode, $tenantId);
                            }
                            // Prices changed here and not uploaded yet stay until the server has answered them.
                            $waitingPrices = app(DeviceRecords::class)->productsWithWaitingPrices($tenantId);
                            foreach ($page['prices'] as $price) {
                                if ((int) $price['branch_id'] !== $branchId || ! in_array($price['product_id'], $productIds, true)) {
                                    throw new RuntimeException('Unexpected branch price.');
                                }
                                $this->storeRow('branch_products', $price, $tenantId, in_array((int) $price['product_id'], $waitingPrices, true)
                                    ? ['stock_quantity', 'retail_price', 'wholesale_price', 'min_wholesale_quantity', 'alert_quantity'] : ['stock_quantity']);
                            }
                            // Older servers do not send offers; keep the local ones in that case.
                            if (array_key_exists('offers', $page)) {
                                DB::table('product_offers')->where('tenant_id', $tenantId)->where('branch_id', $branchId)
                                    ->whereIn('product_id', $productIds)->delete();
                                foreach ($page['offers'] as $offer) {
                                    if ((int) $offer['branch_id'] !== $branchId || ! in_array($offer['product_id'], $productIds, true)) {
                                        throw new RuntimeException('Unexpected branch offer.');
                                    }
                                    $this->storeRow('product_offers', $offer, $tenantId);
                                }
                            }
                        }
                    }, self::LOCK_ATTEMPTS);
                    $after = $page['next'];
                } while ($after !== null);
            }
        } catch (\Throwable $exception) {
            report($exception);
            $this->warn('Catalog synchronization failed. Local data is retained; the next scheduled run will retry.');

            return self::FAILURE;
        }

        $this->info('Products and customers are available locally.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $preservedColumns
     */
    private function storeRow(string $table, array $row, int $tenantId, array $preservedColumns = []): void
    {
        ($this->catalogStore ??= app(LocalCatalogStore::class))->store($table, $row, $tenantId, $preservedColumns);
    }

    private ?LocalCatalogStore $catalogStore = null;
}
