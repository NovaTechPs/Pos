<?php

namespace App\Concerns;

use App\Services\ReturnStockShortage;
use Livewire\Attributes\Locked;

/**
 * Asks before deleting a sales return whose goods are no longer all in stock, showing each product whose
 * stock would go below zero. Approval covers only the return and the quantities that were shown.
 */
trait ConfirmsReturnStockShortage
{
    #[Locked]
    public ?int $shortReturnId = null;

    /** @var list<array{product_id: int, name: string, stock: float, returned: float, after: float}> */
    #[Locked]
    public array $returnShortages = [];

    /** Deletes the return whose shortages the user has just approved. */
    abstract public function deleteShortReturn(): void;

    public function cancelShortReturnDeletion(): void
    {
        $this->shortReturnId = null;
        $this->returnShortages = [];
    }

    protected function askAboutReturnShortage(int $returnId, ReturnStockShortage $shortage): void
    {
        $this->shortReturnId = $returnId;
        $this->returnShortages = $shortage->shortages;
    }

    /**
     * Closes the question and hands over what it showed, or nothing when it was about another return.
     *
     * @return list<array{product_id: int, name: string, stock: float, returned: float, after: float}>
     */
    protected function takeApprovedReturnShortages(?int $returnId): array
    {
        $approved = $returnId !== null && $this->shortReturnId === $returnId ? $this->returnShortages : [];
        $this->cancelShortReturnDeletion();

        return $approved;
    }
}
