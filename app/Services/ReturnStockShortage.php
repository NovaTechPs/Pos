<?php

namespace App\Services;

use App\Models\BranchProduct;
use DomainException;

/**
 * Deleting a sales return would take out more of some products than the branch has left, putting their
 * stock below zero. The user may approve exactly these shortages and delete it anyway.
 *
 * @phpstan-type Shortage array{product_id: int, name: string, stock: float, returned: float, after: float}
 */
class ReturnStockShortage extends DomainException
{
    /** @param  list<Shortage>  $shortages */
    public function __construct(public readonly array $shortages)
    {
        parent::__construct('حذف المرتجع يجعل مخزون بعض أصنافه سالباً، ويحتاج إلى تأكيد.');
    }

    /**
     * Refuses the deletion unless it leaves no product below zero or the user approved the very same shortages.
     *
     * @param  iterable<array{stock: BranchProduct, quantity: float}>  $removals  the units leaving each stock row
     * @param  list<Shortage>  $approved
     */
    public static function refuseUnlessApproved(iterable $removals, array $approved): void
    {
        $shortages = [];
        foreach ($removals as ['stock' => $stock, 'quantity' => $quantity]) {
            $after = (float) $stock->stock_quantity - $quantity;
            if ($after < -0.00001) {
                $shortages[] = [
                    'product_id' => (int) $stock->product_id,
                    'name' => (string) ($stock->product()->withTrashed()->value('name') ?? 'صنف محذوف'),
                    'stock' => round((float) $stock->stock_quantity, 3),
                    'returned' => round($quantity, 3),
                    'after' => round($after, 3),
                ];
            }
        }
        // Loose on purpose: whole floats come back from the browser as integers.
        if ($shortages !== [] && $shortages != $approved) {
            throw new self($shortages);
        }
    }
}
