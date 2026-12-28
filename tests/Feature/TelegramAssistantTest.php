<?php

use App\Models\Branch;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TelegramLink;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TelegramRequestText;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config(['services.telegram.bot_token' => 'test-token', 'services.telegram.webhook_secret' => 'hook-secret', 'services.telegram.chat_id' => null]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    $this->tenant = Tenant::query()->create(['name' => 'متجر النور', 'is_active' => true]);
    $this->branch = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'الفرع الرئيسي', 'domain' => 'main']);
    $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'is_owner' => true]);
    $this->party = fn (string $name, string $type = 'customer', float $balance = 0, array $more = []): Party => Party::query()->create(
        ['tenant_id' => $this->tenant->id, 'name' => $name, 'type' => $type, 'is_active' => true, 'current_balance' => $balance] + $more);
    $this->link = fn (User $user, string $chatId = '1001'): TelegramLink => TelegramLink::query()->create(
        ['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'chat_id' => $chatId, 'linked_at' => now()]);
    $this->employee = function (array $permissions): User {
        $role = Role::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'Seller']);
        $role->permissions()->attach(collect($permissions)->map(fn (string $name) => Permission::query()->firstOrCreate(['name' => $name], ['display_name' => $name, 'group' => 'test'])->id));

        return User::factory()->create(['tenant_id' => $this->tenant->id, 'branch_id' => $this->branch->id, 'role_id' => $role->id, 'is_owner' => false]);
    };
    $post = fn (array $update) => $this->postJson(route('telegram.webhook'), $update, ['X-Telegram-Bot-Api-Secret-Token' => 'hook-secret'])->assertOk();
    $this->say = fn (string $text, string $chatId = '1001') => $post(['message' => ['chat' => ['id' => $chatId, 'type' => 'private'], 'text' => $text]]);
    $this->pressData = fn (string $data, string $chatId = '1001') => $post(['callback_query' => ['id' => 'q', 'data' => $data,
        'message' => ['message_id' => 5, 'chat' => ['id' => $chatId, 'type' => 'private']]]]);
    $this->last = fn (): Request => Http::recorded()->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage'))->last();
    /** The callback data of the button with this label under the last message. */
    $this->button = fn (string $label): ?string => collect(($this->last)()['reply_markup']['inline_keyboard'] ?? [])->flatten(1)
        ->first(fn (array $button): bool => str_contains($button['text'], $label))['callback_data'] ?? null;
    $this->press = fn (string $label) => ($this->pressData)(($this->button)($label) ?? test()->fail("No button «{$label}» under: ".($this->last)()['text']));
});

test('a short sentence makes a receipt only after it is confirmed, and once', function (): void {
    ($this->link)($this->owner);
    $party = ($this->party)('شركة النور', balance: 1200);

    ($this->say)('اعمل سند قبض لشركة النور ٥٠٠ نقدي');

    expect(($this->last)()['text'])->toContain('شركة النور')->toContain('500.00')->toContain('نقدي')->toContain('الفرع الرئيسي')
        ->toContain('الرصيد قبل: 1,200.00 (لنا)')->toContain('الرصيد بعد: 700.00 (لنا)')
        ->and(Payment::query()->count())->toBe(0);

    $confirm = ($this->button)('تأكيد');
    ($this->pressData)($confirm);
    ($this->pressData)($confirm);

    $payment = Payment::query()->sole();
    expect($payment)->type->toBe('receipt')->party_id->toBe($party->id)->amount->toBe('500.00')->payment_method->toBe('cash')
        ->branch_id->toBe($this->branch->id)->created_by->toBe($this->owner->id)
        ->and((float) $party->fresh()->current_balance)->toBe(700.0)
        ->and(DB::table('audit_logs')->where('module', 'Payment')->value('user_id'))->toBe($this->owner->id)
        ->and(($this->last)()['text'])->toContain('تم تنفيذه من قبل');
});

test('the buttons lead step by step to a payment voucher', function (): void {
    ($this->link)($this->owner);
    $party = ($this->party)('مؤسسة الأمل', 'supplier', 900);

    ($this->say)('💸 سند صرف');
    ($this->say)('الامل');
    ($this->say)('كثير');
    expect(($this->last)()['text'])->toContain('لم أفهم المبلغ');
    ($this->say)('300');
    ($this->press)('شيك');
    expect(($this->last)()['text'])->toContain('الرصيد قبل: 900.00 (علينا)')->toContain('الرصيد بعد: 600.00 (علينا)');
    ($this->press)('تأكيد');

    expect(Payment::query()->sole())->type->toBe('payment')->party_id->toBe($party->id)->payment_method->toBe('cheque')
        ->and((float) $party->fresh()->current_balance)->toBe(600.0)
        ->and(($this->last)()['text'])->toContain('تم حفظ سند صرف رقم PY-1');
});

test('an expense keeps its type and note and moves no balance', function (): void {
    ($this->link)($this->owner);

    ($this->say)('مصروف كهرباء المحل 150');
    ($this->press)('تأكيد');
    ($this->say)('مصروف قهوة 20');
    expect(($this->last)()['text'])->toContain('ما نوع المصروف؟');
    ($this->press)('ضيافة');
    ($this->press)('تأكيد');

    [$first, $second] = Payment::query()->orderBy('id')->get()->all();
    expect($first)->expense_category->toBe('كهرباء')->notes->toBe('المحل')->party_id->toBeNull()->amount->toBe('150.00')
        ->and($second)->expense_category->toBe('ضيافة')->notes->toBe('قهوة');
});

test('names that fit several accounts are offered, never guessed', function (): void {
    ($this->link)($this->owner);
    ($this->party)('النور');
    $second = ($this->party)('النور للتجارة', more: ['phone' => '0599111222']);

    ($this->say)('قبض النور 50');
    expect(($this->last)()['text'])->toContain('أي حساب تقصد؟');
    ($this->press)('النور للتجارة');
    ($this->press)('تأكيد');

    expect(Payment::query()->sole()->party_id)->toBe($second->id);
});

test('cancelling saves nothing and its buttons stop working', function (): void {
    ($this->link)($this->owner);
    ($this->party)('النور');
    ($this->say)('قبض النور 50');
    $confirm = ($this->button)('تأكيد');
    ($this->press)('إلغاء');
    ($this->pressData)($confirm);

    expect(Payment::query()->count())->toBe(0);
});

test('an employee writes only the vouchers their role allows, checked again on confirming', function (): void {
    $employee = ($this->employee)(['accounting.receipt.create']);
    ($this->link)($employee);
    ($this->party)('النور');

    ($this->say)('صرف النور 50');
    expect(($this->last)()['text'])->toContain('لا تملك صلاحية');
    ($this->say)('كشف النور');
    expect(($this->last)()['text'])->toContain('لا تملك صلاحية');

    ($this->say)('قبض النور 50');
    $confirm = ($this->button)('تأكيد');
    $employee->role->permissions()->detach();
    ($this->pressData)($confirm);

    expect(($this->last)()['text'])->toContain('لا تملك صلاحية')->and(Payment::query()->count())->toBe(0);
});

test('customers and other chats cannot write vouchers or press the buttons of someone else', function (): void {
    ($this->link)($this->owner);
    $customer = ($this->party)('النور');
    TelegramLink::query()->create(['tenant_id' => $this->tenant->id, 'party_id' => $customer->id, 'chat_id' => '777', 'linked_at' => now()]);

    ($this->say)('قبض النور 50', '777');
    expect(($this->last)()['text'])->toContain('رصيدي');
    ($this->say)('قبض النور 50');
    ($this->pressData)(($this->button)('تأكيد'), '777');

    expect(Payment::query()->count())->toBe(0);
});

test('accounts of another store are never found', function (): void {
    ($this->link)($this->owner);
    $other = Tenant::query()->create(['name' => 'متجر آخر', 'is_active' => true]);
    $foreign = Party::query()->create(['tenant_id' => $other->id, 'name' => 'النور', 'type' => 'customer', 'is_active' => true]);

    ($this->say)('قبض النور 50');
    expect(($this->last)()['text'])->toContain('لا يوجد حساب');
    ($this->pressData)(str_replace(':no', ':p:'.$foreign->id, ($this->button)('إلغاء')));

    expect(($this->last)()['text'])->toContain('مِمّن استلمت؟');
});

test('someone who works in two stores is asked which one', function (): void {
    ($this->link)($this->owner);
    $other = Tenant::query()->create(['name' => 'متجر آخر', 'is_active' => true]);
    Branch::query()->create(['tenant_id' => $other->id, 'name' => 'فرع آخر', 'domain' => 'other']);
    ($this->link)(User::factory()->create(['tenant_id' => $other->id, 'is_owner' => true]));
    $party = Party::query()->create(['tenant_id' => $other->id, 'name' => 'النور', 'type' => 'customer', 'is_active' => true]);

    ($this->say)('قبض النور 50');
    ($this->press)('متجر آخر');
    ($this->press)('تأكيد');

    expect(Payment::query()->sole())->party_id->toBe($party->id)->tenant_id->toBe($other->id);
});

test('the branch and the payment method can be changed before confirming', function (): void {
    ($this->link)($this->owner);
    ($this->party)('النور');
    $second = Branch::query()->create(['tenant_id' => $this->tenant->id, 'name' => 'فرع نابلس', 'domain' => 'nablus']);

    ($this->say)('قبض النور 50');
    ($this->press)('تغيير الفرع');
    ($this->press)('فرع نابلس');
    ($this->press)('تغيير طريقة الدفع');
    ($this->press)('تحويل بنكي');
    ($this->press)('تأكيد');

    expect(Payment::query()->sole())->branch_id->toBe($second->id)->payment_method->toBe('bank_transfer');
});

test('staff get the statement of an account as a PDF for the period', function (): void {
    $this->travelTo('2026-12-27 10:00');
    ($this->link)($this->owner);
    ($this->party)('شركة النور');

    ($this->say)('كشف حساب النور من 1/12');
    ($this->say)('كشف النور');
    ($this->press)('الشهر الماضي');

    $captions = Http::recorded()->map(fn (array $pair) => $pair[0])->filter(fn (Request $request): bool => str_ends_with($request->url(), '/sendDocument'))
        ->map(fn (Request $request): string => collect($request->data())->firstWhere('name', 'caption')['contents'])->values();
    expect($captions[0])->toContain('كشف حساب شركة النور')->toContain('من 2026-12-01 إلى 2026-12-27')
        ->and($captions[1])->toContain('من 2026-11-01 إلى 2026-11-30');
});

test('the sentences are read as written', function (string $text, array $expected): void {
    expect(TelegramRequestText::voucher($text, fn (string $name): bool => in_array($name, ['النور', 'محل 7 نجوم'], true)))
        ->toBe(array_combine(['name', 'amount', 'method', 'notes'], $expected));
})->with([
    ['النور 500', ['النور', '500.00', null, null]],
    ['النور 1,250.50 شيكل شيك', ['النور', '1250.50', 'cheque', null]],
    ['النور 500 دفعة عن فاتورة 33', ['النور', '500.00', null, 'دفعة عن فاتورة 33']],
    ['محل 7 نجوم 500 كاش', ['محل 7 نجوم', '500.00', 'cash', null]],
    ['500 من النور نقدي', ['النور', '500.00', 'cash', null]],
    ['النور -500', ['النور -500', null, null, null]],
    ['النور', ['النور', null, null, null]],
]);

test('statement periods use real dates only', function (string $text, ?string $from, ?string $to): void {
    $this->travelTo('2026-12-27 10:00');
    $period = TelegramRequestText::statement($text)['period'];

    expect($period['from'] ?? null)->toBe($from)->and($period['to'] ?? null)->toBe($to);
})->with([
    ['النور من 1/12 إلى 20/12', '2026-12-01', '2026-12-20'],
    ['النور من 30/12', '2025-12-30', '2026-12-27'],
    ['النور من أول الشهر', '2026-12-01', '2026-12-27'],
    ['النور من 2026-03-05', '2026-03-05', '2026-12-27'],
    ['النور من 31/2', null, null],
    ['النور من 20/12 إلى 1/12', null, null],
]);

test('the webhook asks Telegram for button presses too', function (): void {
    $this->artisan('telegram:set-webhook')->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/setWebhook') && $request['allowed_updates'] === ['message', 'callback_query']);
});
