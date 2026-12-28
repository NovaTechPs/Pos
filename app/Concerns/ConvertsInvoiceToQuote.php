<?php

namespace App\Concerns;

use App\Models\CustomerOrder;
use App\Models\Order;
use App\Models\Party;
use App\Services\CustomerOrderBook;
use App\Services\DataScope;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * «تحويل إلى عرض سعر»: a saved sale's lines saved as an order for its customer («الطلبيات»). The user chooses
 * each time whether the invoice stays as it is or is cancelled, through the page's own invoice deletion.
 */
trait ConvertsInvoiceToQuote
{
    public bool $showConvertToQuoteModal = false;

    /** @var array{id?: int, number?: string, customer?: string, discount?: float, delivery?: float} */
    #[Locked]
    public array $quoteSource = [];

    /** The customer of the quotation; picked in the window when the invoice has none. */
    #[Locked]
    public ?int $quoteCustomerId = null;

    public string $quoteCustomerSearch = '';

    /** The invoice whose deletion, once done, leaves a quotation in its place. */
    #[Locked]
    public ?int $invoiceBecomingQuoteId = null;

    /** The quotation saved last, offered as a PDF or on WhatsApp until closed. */
    public ?array $lastQuote = null;

    /** The open saved sale the user may see, or null. */
    abstract protected function invoiceForQuote(): ?Order;

    abstract public function deleteInvoice(?bool $deleteReceipts = null): void;

    public function openConvertToQuote(): void
    {
        $this->errorMessage = null;
        $invoice = $this->invoiceForQuote();
        $refusal = $invoice ? $this->quoteRefusal($invoice) : 'افتح فاتورة مبيعات محفوظة أولاً لتحويلها إلى عرض سعر.';
        if ($refusal !== null) {
            $this->errorMessage = $refusal;

            return;
        }
        $customer = $invoice->customer_id ? Party::query()->where('tenant_id', $invoice->tenant_id)->find($invoice->customer_id) : null;
        $this->quoteSource = [
            'id' => (int) $invoice->id,
            'number' => (string) $invoice->invoice_number,
            'customer' => (string) $customer?->name,
            'discount' => (float) $invoice->discount,
            'delivery' => (float) $invoice->delivery_fee,
        ];
        $this->quoteCustomerId = $customer?->id;
        $this->quoteCustomerSearch = '';
        $this->showConvertToQuoteModal = true;
    }

    /** @return Collection<int, Party> */
    public function quoteCustomerResults(): Collection
    {
        $search = trim($this->quoteCustomerSearch);

        return Party::query()->where('tenant_id', auth()->user()->tenant_id)->whereIn('type', ['customer', 'both'])->where('is_active', true)
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")))
            ->orderBy('name')->limit(8)->get(['id', 'name', 'phone']);
    }

    public function pickQuoteCustomer(int $customerId): void
    {
        $customer = Party::query()->where('tenant_id', auth()->user()->tenant_id)->whereIn('type', ['customer', 'both'])
            ->where('is_active', true)->find($customerId);
        if ($customer && $this->showConvertToQuoteModal) {
            $this->quoteCustomerId = $customer->id;
            $this->quoteSource['customer'] = $customer->name;
        }
    }

    /** Saves the quotation; with $cancelInvoice the invoice is deleted too, asking about its receipts first. */
    public function convertToQuote(bool $cancelInvoice): void
    {
        if (! $this->showConvertToQuoteModal || ! $this->quoteCustomerId) {
            return;
        }
        $this->showConvertToQuoteModal = false;
        $this->errorMessage = null;
        $invoice = $this->invoiceForQuote();
        if (! $invoice || (int) $invoice->id !== ($this->quoteSource['id'] ?? null)) {
            $this->errorMessage = 'الفاتورة لم تعد متاحة للتحويل.';

            return;
        }
        $refusal = $this->quoteRefusal($invoice);
        if ($refusal === null && $cancelInvoice) {
            $source = app(CustomerOrderBook::class)->sourceOf($invoice);
            $refusal = $source ? 'هذه الفاتورة أُنشئت من الطلبية '.$source.'. احذف الفاتورة فتعود الطلبية مفتوحة كعرض سعر.' : null;
        }
        if ($refusal !== null) {
            $this->errorMessage = $refusal;

            return;
        }
        if ($cancelInvoice) {
            $this->invoiceBecomingQuoteId = (int) $invoice->id;
            $this->deleteInvoice();

            return;
        }
        try {
            $quote = $this->saveInvoiceAsQuote($invoice);
        } catch (\DomainException $error) {
            $this->errorMessage = $error->getMessage();

            return;
        }
        $this->successMessage = 'حُفظ عرض السعر '.$quote->reference.' من الفاتورة '.$invoice->invoice_number.'، وبقيت الفاتورة كما هي.';
    }

    /** Closing the receipts question without an answer gives the conversion up. */
    public function updatedShowDeleteReceiptsModal(): void
    {
        $this->invoiceBecomingQuoteId = null;
    }

    /** Whether the deletion starting now is a conversion of the open invoice; asked once per deletion. */
    protected function takeQuoteConversion(?int $invoiceId): bool
    {
        $converts = $invoiceId !== null && $this->invoiceBecomingQuoteId === $invoiceId;
        $this->invoiceBecomingQuoteId = null;

        return $converts;
    }

    /** Saves the sale's quotation, inside the deletion's transaction when the invoice is cancelled. */
    protected function saveInvoiceAsQuote(Order $invoice): CustomerOrder
    {
        try {
            $quote = app(CustomerOrderBook::class)->fromInvoice(auth()->user(), $invoice, (int) $this->quoteCustomerId);
        } catch (ValidationException $error) {
            throw new \DomainException(collect($error->errors())->flatten()->first() ?: 'تعذر حفظ عرض السعر.');
        }
        $this->lastQuote = ['id' => $quote->id, 'reference' => $quote->reference, 'customer' => $quote->customer_name];

        return $quote;
    }

    private function quoteRefusal(Order $invoice): ?string
    {
        $user = auth()->user();
        if (! $user?->hasPermission('sales_invoices.create')) {
            return 'ليست لديك صلاحية حفظ الطلبيات.';
        }
        if (! DataScope::unrestricted($user)
            && ! in_array((int) $invoice->branch_id, app(DataScope::class)->creatableBranchIds($user, 'sales'), true)) {
            return DataScope::refusal('sales');
        }

        return null;
    }
}
