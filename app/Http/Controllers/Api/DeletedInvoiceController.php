<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DeletedInvoiceBin;
use App\Services\DeletedInvoiceRestorer;
use App\Services\DeviceRecords;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The deleted invoices bin («سلة الفواتير المحذوفة») for the apps. */
class DeletedInvoiceController extends Controller
{
    public function __construct(private DeletedInvoiceBin $bin, private DeletedInvoiceRestorer $restorer) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['nullable', Rule::in(array_keys(DeletedInvoiceBin::KINDS))],
            'search' => ['nullable', 'string', 'max:100'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $user = $this->staffUser($request);
        $kinds = $this->bin->kindsFor($user);
        abort_if($kinds === [], 403, 'لا تملك صلاحية استرجاع الفواتير المحذوفة.');

        return response()->json([
            'kinds' => array_intersect_key(DeletedInvoiceBin::KINDS, array_flip($kinds)),
            'invoices' => $this->bin->list($user, (int) $user->tenant_id, $data)
                ->map(fn (array $row): array => ['deleted_at' => $this->time($row['deleted_at'])] + $row)->all(),
        ]);
    }

    public function show(Request $request, string $kind, int $id): JsonResponse
    {
        $document = $this->restorer->document($this->staffUser($request), $kind, $id);
        abort_unless($document !== null, 404, 'الفاتورة المحذوفة غير موجودة أو ليست ضمن نطاقك.');
        if (! $this->staffUser($request)->can('products.cost.view')) {
            $document['lines'] = array_map(fn (array $line): array => array_diff_key($line, ['cost' => true]), $document['lines']);
        }

        return response()->json(['invoice' => $document]);
    }

    /** Saves the deleted invoice again: under its number (`restore`) or as a new one (`copy`). */
    public function store(Request $request, string $kind, int $id): JsonResponse
    {
        abort_if(config('branch-sync.mode') === 'edge' || app(DeviceRecords::class)->enabled(), 422, 'استرجاع المحذوفات متاح من النظام المركزي فقط.');
        $data = $request->validate([
            'mode' => ['required', 'in:restore,copy'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'paid' => ['nullable', 'numeric', 'min:0', 'max:999999999', 'decimal:0,2'],
            'payment_method' => ['nullable', 'in:cash,card,bank_transfer,cheque'],
        ]);
        $user = $this->staffUser($request);
        abort_unless($user->can(DeletedInvoiceBin::PERMISSIONS[$kind]), 403);
        if ($kind === 'sale' && (float) ($data['paid'] ?? 0) > 0) {
            abort_unless($user->can('accounting.receipt.create'), 403, 'لا تملك صلاحية إنشاء سند قبض.');
        }
        if ($kind === 'pos') {
            abort_unless($user->can('pos.sale.checkout'), 403);
        }
        $restore = $data['mode'] === 'restore';
        try {
            $saved = $this->restorer->save($user, $kind, $id, $restore, $data);
        } catch (DomainException $exception) {
            throw ValidationException::withMessages(['invoice' => $exception->getMessage()]);
        }

        return response()->json([
            'message' => $restore ? 'تم استرجاع '.DeletedInvoiceBin::KINDS[$kind].' برقم '.$saved['number'].'.'
                : 'تم حفظ نسخة جديدة برقم '.$saved['number'].'.',
            'invoice' => $saved,
        ], 201);
    }

    /** The deleted sales invoices, for «المحذوفات» on the app's sales invoice screen. */
    public function sales(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $user = $this->staffUser($request);

        return response()->json(['invoices' => $this->bin->list($user, (int) $user->tenant_id, ['kind' => 'sale'] + $data)->map(fn (array $row): array => [
            'id' => $row['id'], 'invoice_number' => $row['number'], 'customer_name' => $row['party'], 'branch_name' => $row['branch'],
            'invoice_date' => $row['date'], 'total' => $row['total'], 'deleted_at' => $this->time($row['deleted_at']),
        ])->all()]);
    }

    /** A deleted sales invoice as that screen opens it, to review and save it again. */
    public function sale(Request $request, int $order): JsonResponse
    {
        $invoice = $this->show($request, 'sale', $order)->getData(true)['invoice'];

        return response()->json(['invoice' => ['invoice_number' => $invoice['number'], 'invoice_date' => $invoice['date'],
            'customer_id' => $invoice['party_id'], 'customer_name' => $invoice['party'],
            'items' => array_values(array_filter($invoice['lines'], fn (array $line): bool => $line['name'] !== null))] + $invoice]);
    }

    private function time(?CarbonInterface $at): ?string
    {
        return $at?->format('Y-m-d H:i');
    }
}
