<?php

namespace App\Services;

use App\Models\TenantSetting;

/**
 * What the printed sales, purchase and return invoices show, chosen once per store.
 *
 * Every option is on until the store turns it off in the store settings.
 */
class InvoicePrintOptions
{
    public const SETTING = 'invoice_print_options';

    /** @var array<string, array{0: string, 1: string}> Option key => [label, hint]. */
    public const OPTIONS = [
        'discount' => ['الخصم / Discount', 'خانتا «الخصم» و«الخصم%» لكل صنف وسطر الخصم تحت الفاتورة. عند الإخفاء يُطبع المجموع بعد الخصم.'],
        'bonus' => ['البونص / Bonus', 'خانة «بونص» لكل صنف.'],
        'category' => ['التصنيف / Category', 'خانة تصنيف الصنف.'],
        'product_number' => ['رقم الصنف / Item number', 'خانة رقم الصنف.'],
        'balance' => ['أرصدة الحساب / Account balances', 'الرصيد السابق والرصيد الجديد والرصيد الحالي للزبون أو المورد.'],
        'quantity_total' => ['مجموع الكميات / Quantity total', 'مربع مجموع كميات الفاتورة.'],
        'notes' => ['الملاحظات / Notes', 'ملاحظات الفاتورة أسفل الطباعة.'],
    ];

    /** @return array<string, bool> */
    public static function forTenant(?int $tenantId): array
    {
        $saved = $tenantId ? json_decode((string) TenantSetting::get($tenantId, self::SETTING, '{}'), true) : [];
        $saved = is_array($saved) ? $saved : [];

        $options = [];
        foreach (array_keys(self::OPTIONS) as $key) {
            $options[$key] = ! array_key_exists($key, $saved) || (bool) $saved[$key];
        }

        return $options;
    }

    /** @param  array<string, mixed>  $options */
    public static function save(int $tenantId, array $options): void
    {
        $values = [];
        foreach (array_keys(self::OPTIONS) as $key) {
            $values[$key] = (bool) ($options[$key] ?? true);
        }

        TenantSetting::set($tenantId, self::SETTING, in_array(false, $values, true) ? json_encode($values) : null);
    }

    public static function shows(?int $tenantId, string $option): bool
    {
        return self::forTenant($tenantId)[$option] ?? true;
    }

    /**
     * The lines printed under an invoice, alike for sales, purchases and returns:
     * total, discount, payment, then the previous and new account balance.
     *
     * $total is everything charged before the discount, tax included. With the discount
     * hidden the total is printed after the discount, so the lines still add up.
     *
     * @param  array<string, bool>  $options
     * @return list<array{label: string, value: float, final?: bool, attribute?: string}>
     */
    public static function totals(array $options, float $total, float $discount, float $payment, float $taxAmount = 0, ?float $previousBalance = null, ?float $newBalance = null): array
    {
        $showDiscount = $options['discount'] ?? true;
        $shownTotal = $showDiscount ? $total : $total - $discount;
        $rows = [];

        if (round($taxAmount, 2) > 0) {
            $rows[] = ['label' => 'المجموع', 'value' => $shownTotal - $taxAmount];
            $rows[] = ['label' => 'الضريبة', 'value' => $taxAmount, 'attribute' => 'data-invoice-tax'];
            $rows[] = ['label' => 'المجموع شامل الضريبة', 'value' => $shownTotal];
        } else {
            $rows[] = ['label' => 'المجموع', 'value' => $shownTotal];
        }
        if ($showDiscount) {
            $rows[] = ['label' => 'الخصم', 'value' => $discount];
        }
        $rows[] = ['label' => 'دفعة', 'value' => $payment];
        if (($options['balance'] ?? true) && $previousBalance !== null && $newBalance !== null) {
            $rows[] = ['label' => 'رصيد سابق', 'value' => $previousBalance];
            $rows[] = ['label' => 'رصيد جديد', 'value' => $newBalance, 'final' => true];
        }

        return $rows;
    }
}
