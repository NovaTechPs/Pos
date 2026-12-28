<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\CustomerAccount;
use App\Models\CustomerOrder;
use App\Models\Party;
use App\Models\Product;
use App\Models\StoreCustomer;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\WebCategory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A store's public online shop. It is reached through a branch's domain name, shows that branch's
 * products marked for the website at retail prices (wholesale prices for wholesale accounts), and
 * turns a cart into an order request for staff to review.
 */
class OnlineShop
{
    public const SETTING = 'online_shop_enabled';

    /** @return array{name: string, tagline: string, phone: string, logo: ?string, banner: ?string, hero_title: string, hero_text: string, currency: string, primary_color: string, accent_color: string} */
    public function branding(Branch $branch): array
    {
        $tenant = Tenant::query()->findOrFail($branch->tenant_id);
        $overrides = $branch->shop_branding ?? [];
        $setting = fn (string $key, mixed $default = ''): mixed => array_key_exists($key, $overrides)
            ? $overrides[$key] : TenantSetting::get((int) $branch->tenant_id, $key, $default);
        $logo = $setting('shop_logo');
        $banner = $setting('shop_banner');

        return [
            'name' => (string) $setting('shop_name', $tenant->name),
            'phone' => (string) $setting('shop_phone', $branch->phone ?: $tenant->phone),
            'tagline' => (string) $setting('shop_tagline', 'كل ما تحتاجه، في مكان واحد'),
            'logo' => $logo ? Storage::disk('public')->url($logo) : null,
            'banner' => $banner ? Storage::disk('public')->url($banner) : null,
            'hero_title' => (string) $setting('shop_hero_title', 'اختيارات تحبّها، أقرب إليك'),
            'hero_text' => (string) $setting('shop_hero_text', 'تصفّح أقسام متجرنا، اختر ما يناسبك وأرسل طلبك بكل سهولة.'),
            'primary_color' => self::brandColor($setting('shop_primary_color'), '#064b9b'),
            'accent_color' => self::brandColor($setting('shop_accent_color'), '#ffd336'),
            'currency' => match ($setting('currency', 'ILS')) {
                'USD' => '$', 'JOD' => 'د.أ', default => '₪'
            },
        ];
    }

    public static function brandColor(mixed $color, string $default): string
    {
        return is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $color) ? $color : $default;
    }

    /** @return Collection<int, WebCategory> */
    public function webCategories(Branch $branch): Collection
    {
        return WebCategory::query()->where('tenant_id', $branch->tenant_id)->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
    }

    /** The branch whose shop the link opens, or 404 when the store has not opened its shop. */
    public function branch(string $slug): Branch
    {
        $branch = Branch::withoutGlobalScopes()->where('domain', strtolower(trim($slug)))->first();
        abort_unless($branch && Tenant::query()->whereKey($branch->tenant_id)->where('is_active', true)->exists(), 404);
        abort_unless(TenantSetting::getBool((int) $branch->tenant_id, self::SETTING), 404);

        return $branch;
    }

    /** The signed-in customer when the account belongs to this store, otherwise null. */
    public function customer(Branch $branch): ?CustomerAccount
    {
        if ($this->storeCustomer($branch)) {
            return null;
        }
        $account = auth('customer')->user();

        return $account instanceof CustomerAccount && (int) $account->tenant_id === (int) $branch->tenant_id && $account->is_active
            ? $account : null;
    }

    public function priceList(?CustomerAccount $account): string
    {
        return $account?->isWholesale() ? 'wholesale' : 'retail';
    }

    public function storeCustomer(Branch $branch): ?StoreCustomer
    {
        $account = auth('store_customer')->user();

        return $account instanceof StoreCustomer && $account->is_active && (int) $account->tenant_id === (int) $branch->tenant_id ? $account : null;
    }

    /** @param  object  $stock  a branch product, or a product row joined with its branch prices */
    public static function price(object $stock, string $priceList): float
    {
        $wholesale = (float) ($stock->wholesale_price ?? 0);

        return round($priceList === 'wholesale' && $wholesale > 0 ? $wholesale : (float) ($stock->retail_price ?? 0), 2);
    }

    /**
     * Products on sale in the branch's shop: marked for the website and priced. Stock shows only as
     * available or not.
     *
     * @return Collection<int, covariant array{id: int, name: string, product_number: ?string, price: float, available: bool, image: ?string, category_id: ?int}>
     */
    public function catalog(Branch $branch, string $priceList, string $search = '', ?int $categoryId = null, int $limit = 60): Collection
    {
        $search = app(PosProductSearch::class)->normalize(trim($search));

        return Product::withoutGlobalScopes()->where('products.tenant_id', $branch->tenant_id)->whereNull('products.deleted_at')
            ->where('products.show_in_website', true)
            ->join('branch_products', fn ($join) => $join->on('branch_products.product_id', '=', 'products.id')->where('branch_products.branch_id', $branch->id))
            ->where('branch_products.retail_price', '>', 0)
            ->where(fn ($query) => $query->whereNull('products.web_category_id')->orWhereIn('products.web_category_id', WebCategory::query()->where('tenant_id', $branch->tenant_id)->where('is_active', true)->select('id')))
            ->when($categoryId, fn ($query) => $query->where('products.web_category_id', $categoryId))
            ->when($search !== '', fn ($query) => $query->where(function ($match) use ($search, $branch): void {
                foreach (array_slice(array_filter(explode(' ', $search)), 0, 6) as $word) {
                    $match->where(fn ($wordQuery) => $wordQuery->whereLike('products.search_name', '%'.$word.'%')->orWhereLike('products.name', '%'.$word.'%'));
                }
                // The search is in small letters by now, while item numbers are usually saved in capitals.
                $match->orWhereRaw('LOWER(products.product_number) = ?', [$search])
                    ->orWhereExists(fn ($codes) => $codes->selectRaw('1')->from('product_barcodes')->whereColumn('product_barcodes.product_id', 'products.id')
                        ->where('product_barcodes.tenant_id', $branch->tenant_id)->whereRaw('LOWER(product_barcodes.barcode) = ?', [$search]));
            }))
            ->orderByRaw('CASE WHEN branch_products.stock_quantity > 0 THEN 0 ELSE 1 END')->orderBy('products.name')
            ->limit($limit)
            ->get(['products.id', 'products.name', 'products.product_number', 'products.image', 'products.web_category_id',
                'branch_products.retail_price', 'branch_products.wholesale_price', 'branch_products.stock_quantity'])
            ->map(fn (Product $product): array => [
                'id' => (int) $product->id, 'name' => $product->name, 'product_number' => $product->product_number,
                'price' => self::price($product, $priceList), 'available' => (float) $product->getAttribute('stock_quantity') > 0,
                'image' => $product->image ? (Str::startsWith($product->image, ['http://', 'https://']) ? $product->image : Storage::url($product->image)) : null,
                'category_id' => $product->web_category_id ? (int) $product->web_category_id : null,
            ]);
    }

    /**
     * The cart's lines with current prices; products no longer on sale drop out.
     *
     * @param  array<int|string, float|int|string>  $cart  product id => quantity
     * @return Collection<int, array{id: int, name: string, price: float, quantity: float, total: float, available: bool}>
     */
    public function cartLines(Branch $branch, string $priceList, array $cart): Collection
    {
        $quantities = collect($cart)->mapWithKeys(fn ($quantity, $productId): array => [(int) $productId => round((float) $quantity, 3)])->filter(fn (float $quantity): bool => $quantity > 0);
        if ($quantities->isEmpty()) {
            return collect();
        }

        return Product::withoutGlobalScopes()->where('products.tenant_id', $branch->tenant_id)->whereNull('products.deleted_at')
            ->where('products.show_in_website', true)->whereIn('products.id', $quantities->keys())
            ->where(fn ($query) => $query->whereNull('products.web_category_id')->orWhereIn('products.web_category_id', WebCategory::query()->where('tenant_id', $branch->tenant_id)->where('is_active', true)->select('id')))
            ->join('branch_products', fn ($join) => $join->on('branch_products.product_id', '=', 'products.id')->where('branch_products.branch_id', $branch->id))
            ->where('branch_products.retail_price', '>', 0)
            ->get(['products.id', 'products.name', 'branch_products.retail_price', 'branch_products.wholesale_price', 'branch_products.stock_quantity'])
            ->map(function (Product $product) use ($quantities, $priceList): array {
                $price = self::price($product, $priceList);
                $quantity = $quantities[(int) $product->id];

                return ['id' => (int) $product->id, 'name' => $product->name, 'price' => $price, 'quantity' => $quantity,
                    'total' => round($price * $quantity, 2), 'available' => (float) $product->getAttribute('stock_quantity') > 0];
            })->values();
    }

    /**
     * Turns a cart into an order request. Prices are read again from the branch, never from the browser.
     *
     * @param  array<int|string, float|int|string>  $cart  product id => quantity
     * @param  array{name: string, phone: string, address?: ?string, notes?: ?string}  $contact
     */
    public function placeOrder(Branch $branch, array $cart, array $contact, ?CustomerAccount $account = null, ?StoreCustomer $storeCustomer = null): CustomerOrder
    {
        abort_if($account && ($storeCustomer || ! $account->is_active || (int) $account->tenant_id !== (int) $branch->tenant_id), 403);
        abort_if($storeCustomer && (! $storeCustomer->is_active || (int) $storeCustomer->tenant_id !== (int) $branch->tenant_id), 403);
        $quantities = collect($cart)->mapWithKeys(fn ($quantity, $productId): array => [(int) $productId => round((float) $quantity, 3)])
            ->filter(fn (float $quantity, int $productId): bool => $productId > 0 && $quantity > 0);
        if ($quantities->isEmpty() || $quantities->count() > 200 || $quantities->contains(fn (float $quantity): bool => $quantity > 100000)) {
            throw ValidationException::withMessages(['cart' => 'السلة فارغة أو الكميات غير صحيحة.']);
        }
        $priceList = $this->priceList($account);
        $stock = BranchProduct::withoutGlobalScopes()->where('tenant_id', $branch->tenant_id)->where('branch_id', $branch->id)
            ->whereIn('product_id', $quantities->keys())->where('retail_price', '>', 0)
            ->whereHas('product', fn ($product) => $product->withoutGlobalScopes()->whereNull('deleted_at')->where('show_in_website', true)
                ->where(fn ($query) => $query->whereNull('web_category_id')->orWhereIn('web_category_id', WebCategory::query()->where('tenant_id', $branch->tenant_id)->where('is_active', true)->select('id'))))
            ->with(['product' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'name')])->get()->keyBy('product_id');
        if ($stock->count() !== $quantities->count()) {
            throw ValidationException::withMessages(['cart' => 'بعض الأصناف لم تعد متاحة في المتجر. حدّث السلة.']);
        }

        return DB::transaction(function () use ($branch, $quantities, $stock, $priceList, $contact, $account, $storeCustomer): CustomerOrder {
            $order = CustomerOrder::query()->create([
                'tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id,
                'party_id' => $account?->party_id, 'customer_account_id' => $account?->id,
                'store_customer_id' => $storeCustomer?->id,
                'reference' => DocumentNumber::onlineOrder($branch->tenant_id),
                'tracking_token' => Str::random(48),
                'customer_name' => trim($contact['name']), 'customer_phone' => trim($contact['phone']),
                'customer_address' => trim((string) ($contact['address'] ?? '')) ?: null,
                'notes' => trim((string) ($contact['notes'] ?? '')) ?: null,
                'price_list' => $priceList, 'status' => 'new', 'total' => 0,
            ]);
            $total = 0.0;
            foreach ($quantities as $productId => $quantity) {
                $price = self::price($stock[$productId], $priceList);
                $lineTotal = round($price * $quantity, 2);
                $total += $lineTotal;
                $order->items()->create(['tenant_id' => $branch->tenant_id, 'product_id' => $productId, 'product_name' => $stock[$productId]->product?->name, 'quantity' => $quantity, 'unit_price' => $price, 'total' => $lineTotal]);
            }
            $order->update(['total' => round($total, 2)]);

            return $order;
        });
    }

    /** Creates a retail customer and their sign-in. A phone already registered with the store is refused. */
    public function register(Branch $branch, string $name, string $phone, string $password, ?string $address = null): CustomerAccount
    {
        $phone = CustomerAccount::normalizePhone($phone);
        if (CustomerAccount::query()->where('tenant_id', $branch->tenant_id)->where('phone', $phone)->exists()) {
            throw ValidationException::withMessages(['phone' => 'رقم الهاتف مسجل مسبقاً. سجّل الدخول بدلاً من ذلك.']);
        }

        return DB::transaction(function () use ($branch, $name, $phone, $password, $address): CustomerAccount {
            $party = Party::query()->withoutGlobalScopes()->create([
                'tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id, 'name' => trim($name), 'phone' => $phone,
                'address' => $address ? trim($address) : null, 'type' => 'customer', 'is_active' => true,
                'opening_balance' => 0, 'current_balance' => 0,
                'created_by' => Tenant::query()->whereKey($branch->tenant_id)->value('owner_id'),
            ]);

            return CustomerAccount::query()->create([
                'tenant_id' => $branch->tenant_id, 'party_id' => $party->id, 'phone' => $phone, 'password' => $password,
                'price_list' => 'retail', 'is_active' => true,
            ]);
        });
    }

    /**
     * The customer's account statement, from the same ledger staff see.
     *
     * @return array{rows: Collection<int, \stdClass>, columns: array<string, string>, summary: array<string, mixed>}
     */
    public function statement(CustomerAccount $account): array
    {
        $owner = User::query()->where('tenant_id', $account->tenant_id)->where('is_owner', true)->orderBy('id')->first();
        abort_unless($owner !== null, 404);
        $definition = (new ReportingService($owner, null, false))->prepare('statement', [
            'from' => '2000-01-01', 'to' => now()->toDateString(), 'party_id' => $account->party_id,
            'party_type' => 'all', 'balance_side' => 'all', 'stock_filter' => 'all', 'search' => '',
        ]);

        return ['rows' => $definition['query']->get(), 'columns' => $definition['columns'], 'summary' => $definition['summary']];
    }
}
