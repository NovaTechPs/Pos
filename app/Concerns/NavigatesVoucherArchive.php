<?php

namespace App\Concerns;

use App\Models\Payment;
use App\Services\DesktopPosConnection;
use App\Services\DeviceRecords;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lets a voucher page browse saved vouchers like the invoice archive: previous, next and lookup by number.
 * Employees move only through the vouchers they created; the store owner moves through all of them.
 */
trait NavigatesVoucherArchive
{
    public string $voucherArchiveSearch = '';

    /** A saved voucher opens for viewing only; «تعديل» unlocks its fields, like a saved invoice. */
    public bool $voucherLocked = false;

    /** A customer made on this device may have been uploaded, and got its central number, while the form was open. */
    public function hydrateNavigatesVoucherArchive(): void
    {
        $this->partyId = app(DeviceRecords::class)->currentPartyId($this->partyId);
    }

    /** On a desktop device, reads the chosen account's balance from the server when it answers. */
    protected function refreshPartyFromCentral(int $partyId): void
    {
        $connection = app(DesktopPosConnection::class);
        $branchId = $this->deviceBranchId();
        if ($connection->enabled() && $branchId && ! DeviceRecords::isLocalId($partyId)) {
            $connection->read((int) $this->getTenantId(), $branchId, 'customers', ['ids' => [$partyId]]);
        }
    }

    protected function deviceBranchId(): int
    {
        return (int) (auth()->user()?->activeBranchId() ?: auth()->user()?->branch_id);
    }

    public function unlockVoucher(): void
    {
        if ($this->paymentId && ! $this->refuseVoucherOutOfScope($this->paymentId)) {
            $this->voucherLocked = false;
        }
    }

    /** Opens a saved voucher ready to edit (the edit button of the vouchers list). */
    public function editVoucherNow(int $id): void
    {
        $this->edit($id);
        if ($this->paymentId && ! $this->refuseVoucherOutOfScope($this->paymentId)) {
            $this->voucherLocked = false;
        }
    }

    /**
     * True, with a message, when the data scope lets the user see this voucher but not change it
     * («عرض فقط» in its branch, or «ما أنشأه فقط» for someone else's voucher).
     */
    protected function refuseVoucherOutOfScope(?int $id): bool
    {
        if (! $id) {
            return false;
        }
        $voucher = Payment::query()->where('tenant_id', $this->getTenantId())->find($id);
        if ($voucher && ! app(DeviceRecords::class)->mayChangeVoucher($voucher)) {
            $this->dispatch('toast', type: 'error', message: 'رُحّل هذا السند إلى السيرفر؛ عدّله أو احذفه من النظام المركزي.');

            return true;
        }
        if (! $voucher || $voucher->mayBeChangedBy(auth()->user())) {
            return false;
        }
        $this->dispatch('toast', type: 'error', message: 'لا تملك صلاحية تعديل هذا السند في هذا الفرع.');

        return true;
    }

    /** True, with a message, while a saved voucher is still view-only. */
    protected function refuseLockedVoucher(): bool
    {
        if ($this->paymentId && $this->refuseVoucherOutOfScope($this->paymentId)) {
            return true;
        }
        if (! $this->voucherLocked || ! $this->paymentId) {
            return false;
        }
        $this->dispatch('toast', type: 'error', message: 'اضغط «تعديل» أولاً لتعديل السند.');

        return true;
    }

    abstract protected function getTenantId(): ?int;

    abstract public function edit(int $id): void;

    abstract public function openCreate(): void;

    /** The voucher type this page manages: receipt or payment. */
    abstract protected function voucherArchiveType(): string;

    abstract protected function generateVoucherNumber(): string;

    /**
     * The number a new voucher is saved under. The form shows a number when it opens; if another
     * user saved a voucher with that number meanwhile, the next free number is used instead of failing.
     */
    protected function freeVoucherNumber(string $shown): string
    {
        $taken = fn (string $number): bool => Payment::withTrashed()->where('tenant_id', $this->getTenantId())
            ->where('voucher_number', $number)->exists();
        $number = trim($shown) !== '' ? trim($shown) : $this->generateVoucherNumber();
        for ($attempt = 0; $taken($number) && $attempt < 5; $attempt++) {
            $number = $this->generateVoucherNumber();
        }
        while ($taken($number)) {
            $number = $this->generateVoucherNumber().'-'.random_int(100, 999);
        }

        return $number;
    }

    /** @return Builder<Payment> */
    private function voucherArchiveQuery(): Builder
    {
        return Payment::query()->visibleTo(auth()->user())
            ->where('tenant_id', $this->getTenantId())
            ->where('type', $this->voucherArchiveType())
            // Return refunds and salary payments are changed from their own screens, so the archive skips them.
            ->whereNull('purchase_return_id')
            ->whereNull('employee_payment_id')
            ->whereNotExists(fn ($jobs) => $jobs->selectRaw('1')->from('casual_jobs')->whereColumn('casual_jobs.payment_id', 'payments.id'))
            ->where(fn (Builder $query) => $query->whereNull('order_id')
                ->orWhereHas('order', fn (Builder $order) => $order->where('type', '!=', 'return')));
    }

    public function previousVoucher(): void
    {
        $previous = $this->voucherArchiveQuery()
            ->when($this->paymentId, fn (Builder $query) => $query->where('id', '<', $this->paymentId))
            ->latest('id')->first();
        if (! $previous) {
            $this->dispatch('toast', type: 'info', message: 'لا يوجد سند أقدم.');

            return;
        }
        $this->edit($previous->id);
    }

    public function nextVoucher(): void
    {
        if (! $this->paymentId) {
            return;
        }
        $next = $this->voucherArchiveQuery()->where('id', '>', $this->paymentId)->oldest('id')->first();
        if (! $next) {
            // Past the newest voucher, start a new one like the invoice archive does.
            $this->openCreate();

            return;
        }
        $this->edit($next->id);
    }

    /** The number searched for when it belongs to a deleted voucher of this page and to no saved one, otherwise null. */
    protected function deletedVoucherNumber(string $search): ?string
    {
        $search = trim($search);
        if ($search === '' || ! $this->getTenantId()) {
            return null;
        }
        $matches = Payment::withTrashed()->visibleTo(auth()->user())
            ->where('tenant_id', $this->getTenantId())
            ->where('type', $this->voucherArchiveType())
            ->whereRaw('LOWER(voucher_number) = LOWER(?)', [$search])
            ->get(['id', 'voucher_number', 'deleted_at']);

        return $matches->contains(fn (Payment $voucher): bool => ! $voucher->trashed()) ? null : $matches->first()?->voucher_number;
    }

    public function searchVoucherArchive(): void
    {
        $digits = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];
        $search = trim(strtr($this->voucherArchiveSearch, $digits));
        if (mb_strlen($search) > 100) {
            return;
        }
        if ($search === '') {
            $this->showVoucherList('');

            return;
        }
        $deletedNumber = $this->deletedVoucherNumber($search);
        if ($deletedNumber !== null) {
            $this->dispatch('toast', type: 'error', message: 'السند '.$deletedNumber.' محذوف.');

            return;
        }
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
        $voucher = $this->voucherArchiveQuery()
            ->where(fn (Builder $query) => $query->where('voucher_number', $search)
                ->orWhereRaw("LOWER(voucher_number) LIKE LOWER(?) ESCAPE '!'", ['%'.$escaped.'%']))
            ->orderByRaw('CASE WHEN voucher_number = ? THEN 0 ELSE 1 END', [$search])
            ->orderByRaw('CASE WHEN LOWER(voucher_number) = LOWER(?) THEN 0 ELSE 1 END', [$search])
            ->latest('id')->first();
        if (! $voucher) {
            $byParty = $this->voucherArchiveQuery()
                ->whereHas('party', fn (Builder $party) => $party
                    ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", ['%'.$escaped.'%'])
                    ->orWhereRaw("LOWER(phone) LIKE LOWER(?) ESCAPE '!'", ['%'.$escaped.'%']))
                ->latest('id')->limit(2)->pluck('id');
            if ($byParty->isEmpty()) {
                $this->dispatch('toast', type: 'error', message: 'لم يتم العثور على سند مطابق: '.$search);

                return;
            }
            if ($byParty->count() > 1) {
                // Several vouchers for that account: list them to pick one.
                $this->showVoucherList($search);

                return;
            }
            $voucher = $this->voucherArchiveQuery()->findOrFail($byParty->first());
        }
        $this->voucherArchiveSearch = '';
        $this->edit($voucher->id);
    }

    /** Closes the voucher window onto the list of saved vouchers, filtered by the search. */
    private function showVoucherList(string $search): void
    {
        $this->voucherArchiveSearch = '';
        $this->showForm = false;
        $this->tableSearch = $search;
        $this->resetPage();
        unset($this->items);
    }
}
