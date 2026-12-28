<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Purchase;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The deleted invoices bin: sales, POS, purchase invoices and returns that were deleted can be opened
 * again on their own screen as a new, unsaved invoice. «استرجاع» saves it back under its old number and
 * takes it out of the bin; «نسخ» saves a new invoice and leaves the deleted one in the bin.
 */
class DeletedInvoiceBin
{
    /** @var array<string, string> */
    public const KINDS = [
        'sale' => 'فاتورة مبيعات',
        'pos' => 'فاتورة نقطة بيع',
        'sale_return' => 'مردود مبيعات',
        'pos_return' => 'مرتجع نقطة بيع',
        'purchase' => 'فاتورة مشتريات',
        'purchase_return' => 'مردود مشتريات',
    ];

    /** @var array<string, string> */
    public const PERMISSIONS = [
        'sale' => 'sales_invoices.create',
        'pos' => 'pos.view',
        'sale_return' => 'returns.create',
        'pos_return' => 'returns.create',
        'purchase' => 'purchases.create',
        'purchase_return' => 'returns.create',
    ];

    /** @var array<string, string> */
    public const SCOPES = [
        'sale' => 'sales',
        'pos' => 'pos',
        'sale_return' => 'returns',
        'pos_return' => 'returns',
        'purchase' => 'purchases',
        'purchase_return' => 'returns',
    ];

    /** How many deleted invoices of each kind the list shows at most. */
    private const LIMIT = 200;

    public function __construct(private DataScope $dataScope) {}

    /**
     * The kinds of deleted invoices the user may bring back.
     *
     * @return list<string>
     */
    public function kindsFor(User $user): array
    {
        return array_values(array_filter(array_keys(self::KINDS), fn (string $kind): bool => $user->can(self::PERMISSIONS[$kind])));
    }

    /**
     * The deleted invoices the user may bring back, newest deletion first.
     *
     * @param  array{kind?: ?string, search?: ?string, from?: ?string, to?: ?string}  $filters  the days are those of the deletion
     * @return Collection<int, array{kind: string, id: int, number: string, party: ?string, branch: ?string, date: ?string, total: float, deleted_at: ?CarbonInterface}>
     */
    public function list(User $user, int $tenantId, array $filters = []): Collection
    {
        $search = trim($filters['search'] ?? '');
        $from = ($filters['from'] ?? null) ?: null;
        $to = ($filters['to'] ?? null) ?: null;
        $wanted = $filters['kind'] ?? '';
        $kinds = array_filter($this->kindsFor($user), fn (string $kind): bool => $wanted === '' || $wanted === $kind);
        $rows = collect();

        foreach ($kinds as $kind) {
            if (in_array($kind, ['sale', 'pos', 'sale_return', 'pos_return'], true)) {
                $orders = Order::onlyTrashed()
                    ->where('tenant_id', $tenantId)
                    ->tap(fn ($query) => $this->constrainOrderKind($query, $kind))
                    ->tap(fn ($query) => $this->dataScope->apply($query, $user, self::SCOPES[$kind]))
                    ->when($search !== '', fn ($query) => $query->where(fn ($matches) => $matches
                        ->whereInvoiceNumber($search, partial: true)->orWhere('customer_name', 'like', '%'.$search.'%')))
                    ->when($from, fn ($query) => $query->whereDate('deleted_at', '>=', $from))
                    ->when($to, fn ($query) => $query->whereDate('deleted_at', '<=', $to))
                    ->with('branch:id,name')
                    ->latest('deleted_at')->limit(self::LIMIT)
                    ->get(['id', 'branch_id', 'invoice_number', 'customer_name', 'invoice_date', 'created_at', 'total', 'deleted_at']);
                $rows = $rows->concat($orders->map(fn (Order $order): array => [
                    'kind' => $kind, 'id' => $order->id, 'number' => (string) $order->invoice_number, 'party' => $order->customer_name,
                    'branch' => $order->branch?->name, 'date' => ($order->invoice_date ?? $order->created_at)?->format('Y-m-d'),
                    'total' => abs((float) $order->total), 'deleted_at' => $order->deleted_at,
                ]));

                continue;
            }

            [$table, $numberColumn, $deletedColumn] = $kind === 'purchase'
                ? ['purchases', 'reference_number', 'deleted_at']
                : ['deleted_purchase_returns', 'reference_number', 'created_at'];
            $records = DB::table($table.' as d')
                ->leftJoin('parties as p', 'p.id', '=', 'd.supplier_id')
                ->leftJoin('branches as b', 'b.id', '=', 'd.branch_id')
                ->where('d.tenant_id', $tenantId)
                ->when($kind === 'purchase', fn ($query) => $query->whereNotNull('d.deleted_at'))
                ->tap(fn ($query) => $this->dataScope->apply($query, $user, self::SCOPES[$kind], 'd.branch_id', 'd.created_by'))
                ->when($search !== '', fn ($query) => $query->where(fn ($matches) => $matches
                    ->where('d.'.$numberColumn, 'like', '%'.$search.'%')
                    ->orWhere('d.'.$numberColumn, 'like', '%'.ScannedCode::documentNumber($search).'%')->orWhere('p.name', 'like', '%'.$search.'%')))
                ->when($from, fn ($query) => $query->whereDate('d.'.$deletedColumn, '>=', $from))
                ->when($to, fn ($query) => $query->whereDate('d.'.$deletedColumn, '<=', $to))
                ->orderByDesc('d.'.$deletedColumn)->limit(self::LIMIT)
                ->get(['d.id', 'd.'.$numberColumn.' as number', 'p.name as party', 'b.name as branch', 'd.invoice_date', 'd.total', 'd.'.$deletedColumn.' as deleted_at']);
            $rows = $rows->concat($records->map(fn (object $record): array => [
                'kind' => $kind, 'id' => (int) $record->id, 'number' => (string) $record->number, 'party' => $record->party,
                'branch' => $record->branch, 'date' => $record->invoice_date ? substr((string) $record->invoice_date, 0, 10) : null,
                'total' => abs((float) $record->total), 'deleted_at' => $record->deleted_at ? Carbon::parse($record->deleted_at) : null,
            ]));
        }

        return $rows->sortByDesc(fn (array $row): int => $row['deleted_at']?->getTimestamp() ?? 0)->values();
    }

    /** A deleted sales, POS or sales return invoice of the store that the user may see. */
    public function trashedOrder(User $user, int $tenantId, int $orderId, string $kind): ?Order
    {
        $order = Order::onlyTrashed()
            ->where('tenant_id', $tenantId)
            ->tap(fn ($query) => $this->constrainOrderKind($query, $kind))
            ->with('items.product')
            ->find($orderId);

        return $order && $this->mayOpen($user, $kind, $order->branch_id, $order->created_by) ? $order : null;
    }

    /** A deleted purchase invoice of the store that the user may see. */
    public function trashedPurchase(User $user, int $tenantId, int $purchaseId): ?object
    {
        $purchase = DB::table('purchases')->where('tenant_id', $tenantId)->whereNotNull('deleted_at')->where('id', $purchaseId)->first();

        return $purchase && $this->mayOpen($user, 'purchase', $purchase->branch_id, $purchase->created_by) ? $purchase : null;
    }

    /** A deleted purchase return kept in the bin that the user may see. */
    public function deletedPurchaseReturn(User $user, int $tenantId, int $id): ?object
    {
        $return = DB::table('deleted_purchase_returns')->where('tenant_id', $tenantId)->where('id', $id)->first();

        return $return && $this->mayOpen($user, 'purchase_return', $return->branch_id, $return->created_by) ? $return : null;
    }

    /** Limits a query of trashed orders to one kind of the bin. */
    public function constrainOrderKind(BuilderContract $query, string $kind): void
    {
        match ($kind) {
            'sale' => $query->where('type', 'wholesale'),
            'pos' => $query->where('type', 'pos'),
            'sale_return' => $query->where('type', 'return')->where('source', 'web')->whereNull('original_order_id')->whereNull('shift_id'),
            // Every other sales return (a POS cash return, a return of an invoice, one from the apps) is
            // brought back as it was, straight from the bin, since no return screen re-enters it.
            'pos_return' => $query->where('type', 'return')->whereNot(fn ($webReturn) => $webReturn->where('source', 'web')
                ->whereNull('original_order_id')->whereNull('shift_id')),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * Keeps a deleted purchase return in the bin, since its row and lines are removed from purchase_returns.
     *
     * @param  Collection<int, \stdClass>  $lines
     */
    public function keepPurchaseReturn(\stdClass $return, Collection $lines, ?int $deletedBy): void
    {
        DB::table('deleted_purchase_returns')->insert([
            'tenant_id' => $return->tenant_id,
            'branch_id' => $return->branch_id,
            'supplier_id' => $return->supplier_id,
            'reference_number' => (string) $return->reference_number,
            'invoice_date' => $return->created_at ? substr((string) $return->created_at, 0, 10) : null,
            'total' => (float) $return->total,
            'payload' => json_encode([
                'discount_type' => $return->discount_type ?? 'fixed',
                'discount_rate' => (float) ($return->discount_rate ?? 0),
                'tax_amount' => (float) ($return->tax_amount ?? 0),
                'paid_amount' => (float) ($return->paid_amount ?? 0),
                'payment_method' => $return->payment_method ?? 'cash',
                'notes' => $return->notes,
                'lines' => $lines->map(fn (\stdClass $line): array => [
                    'product_id' => (int) $line->product_id,
                    'quantity' => (float) $line->quantity,
                    'bonus_quantity' => (float) ($line->bonus_quantity ?? 0),
                    'unit_cost' => (float) $line->unit_cost,
                ])->values()->all(),
            ], JSON_UNESCAPED_UNICODE),
            'created_by' => $return->created_by,
            'deleted_by' => $deletedBy,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Takes a restored invoice out of the bin. Its deleted original is removed for good, which also frees
     * its number for the restored invoice. Call it inside the transaction that saves the restored invoice.
     */
    public function forgetRestored(string $kind, int $tenantId, int $id): void
    {
        match ($kind) {
            'sale', 'pos', 'sale_return' => Order::onlyTrashed()->where('tenant_id', $tenantId)->whereKey($id)->lockForUpdate()->first()?->forceDelete(),
            'purchase' => Purchase::onlyTrashed()->where('tenant_id', $tenantId)->whereKey($id)->lockForUpdate()->first()?->forceDelete(),
            'purchase_return' => DB::table('deleted_purchase_returns')->where('tenant_id', $tenantId)->where('id', $id)->delete(),
            default => null,
        };
    }

    /** Whether the kind is brought back straight from the bin rather than opened again on its screen. */
    public static function restoresInPlace(string $kind): bool
    {
        return $kind === 'pos_return';
    }

    /**
     * The screen that opens a deleted invoice as a new one: $mode is «restore» or «copy».
     *
     * @param  'sale'|'pos'|'sale_return'|'pos_return'|'purchase'|'purchase_return'  $kind
     */
    public static function screenUrl(string $kind, int $id, string $mode): string
    {
        // A POS return is restored in the bin itself; its copy becomes a new return in the POS cart.
        if ($kind === 'pos_return') {
            return route('tenant.pos', ['copy_return' => $id]);
        }

        $route = match ($kind) {
            'sale' => 'tenant.sale-invoices',
            'pos' => 'tenant.pos',
            'sale_return' => 'tenant.sales-returns',
            'purchase' => 'tenant.purchase-invoices',
            'purchase_return' => 'tenant.purchase-returns',
        };

        return route($route, [$mode => $id]);
    }

    /** Deleted purchase invoices of the store, for the bin list. */
    public function trashedPurchasesQuery(int $tenantId): Builder
    {
        return DB::table('purchases')->where('tenant_id', $tenantId)->whereNotNull('deleted_at');
    }

    private function mayOpen(User $user, string $kind, mixed $branchId, mixed $createdBy): bool
    {
        return $user->can(self::PERMISSIONS[$kind])
            && $this->dataScope->canView($user, self::SCOPES[$kind], $branchId ? (int) $branchId : null, $createdBy ? (int) $createdBy : null);
    }
}
