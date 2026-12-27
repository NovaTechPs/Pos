<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Party;
use App\Models\Payment;
use App\Models\TelegramLink;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Lets linked staff write receipt, payment and expense vouchers and get account statements from the
 * Telegram bot, with short sentences or step by step with buttons.
 *
 * What was understood so far is a draft kept for half an hour per chat; each step fills one missing
 * part. Nothing is saved before the staff member presses «تأكيد» under the full details, and one draft
 * saves one voucher however many times it is pressed.
 *
 * @phpstan-type Draft array{id: string, type: string, step: string, text: string, link_id: ?int, party_id: ?int, category: ?string, amount: ?string, method: ?string, branch_id: ?int, notes: ?string, from: ?string, to: ?string}
 */
class TelegramAssistant
{
    public const HELP = "السندات وكشف الحساب — بالأزرار أو بجملة قصيرة:\n• قبض النور 500\n• صرف الأمل 300 شيك\n• مصروف كهرباء 150\n• كشف النور من 1/12\nلا يُحفظ أي سند قبل أن تضغط «تأكيد».";

    /** The keyboard staff see under the chat; each button sends its text. */
    public const KEYBOARD = [
        'keyboard' => [[['text' => '💰 سند قبض'], ['text' => '💸 سند صرف']], [['text' => '🧾 مصروف'], ['text' => '📄 كشف حساب']]],
        'resize_keyboard' => true, 'is_persistent' => true,
    ];

    private const TITLES = ['receipt' => '💰 سند قبض', 'payment' => '💸 سند صرف', 'expense' => '🧾 سند مصروف', 'statement' => '📄 كشف حساب'];

    /** The same permissions as the web pages of these vouchers. */
    private const PERMISSIONS = ['receipt' => 'accounting.receipt.create', 'payment' => 'accounting.voucher.create', 'expense' => 'accounting.voucher.create'];

    private const METHODS = ['cash' => 'نقدي', 'cheque' => 'شيك', 'card' => 'بطاقة', 'bank_transfer' => 'تحويل بنكي'];

    private const PERIODS = ['month' => 'هذا الشهر', 'last' => 'الشهر الماضي', 'quarter' => 'آخر 3 أشهر', 'year' => 'هذه السنة'];

    private const DRAFT_MINUTES = 30;

    private const MAX_CHOICES = 8;

    public function __construct(private TelegramAlert $telegram, private TelegramNotifier $notifier, private VoucherWriter $vouchers) {}

    /** Starts a request when a staff member's message asks for one. Returns whether the message was handled. */
    public function begin(string $chatId, string $text): bool
    {
        $request = TelegramRequestText::request($text);
        if (! $request) {
            return false;
        }
        $links = $this->staffLinks($chatId);
        // «كشف» alone from a chat that is also a customer's asks for their own statement, as before.
        if ($links->isEmpty() || ($request['type'] === 'statement' && $request['rest'] === ''
            && TelegramLink::query()->where('chat_id', $chatId)->whereNotNull('party_id')->exists())) {
            return false;
        }

        $draft = ['id' => Str::random(10), 'type' => $request['type'], 'step' => '', 'text' => $request['rest'], 'link_id' => null, 'party_id' => null,
            'category' => null, 'amount' => null, 'method' => null, 'branch_id' => null, 'notes' => null, 'from' => null, 'to' => null];
        if ($links->count() > 1) {
            $this->ask($chatId, $draft, 'store', self::TITLES[$draft['type']]."\nفي أي متجر؟", $links->mapWithKeys(
                fn (TelegramLink $link): array => ['s:'.$link->id => (string) Tenant::query()->whereKey($link->tenant_id)->value('name')])->all());

            return true;
        }
        $this->read($chatId, $draft, $links->firstOrFail());

        return true;
    }

    /** Takes a message as the answer to the question of the open draft. Returns false when there is none. */
    public function answer(string $chatId, string $text): bool
    {
        $draft = $this->draft($chatId);
        $link = $draft ? $this->link($chatId, $draft) : null;
        $text = TelegramRequestText::clean($text);
        if (! $draft || ($draft['step'] !== 'store' && ! $link) || str_starts_with($text, '/')) {
            return false;
        }
        if (in_array(TelegramRequestText::comparable($text), ['الغاء', 'الغ'], true)) {
            $this->cancel($chatId);

            return true;
        }
        if (! $link) {
            return false;
        }

        switch ($draft['step']) {
            case 'party':
                $this->findParty($chatId, $draft, $link, $text);
                break;
            case 'category':
                $draft['category'] = TelegramRequestText::expenseCategory($text)['category'];
                $this->next($chatId, $draft, $link);
                break;
            case 'amount':
                $draft['amount'] = TelegramRequestText::amount($text);
                $draft['amount'] === null
                    ? $this->telegram->sendTo($chatId, 'لم أفهم المبلغ. اكتبه بالأرقام فقط، مثلاً: 500 أو 1250.50')
                    : $this->next($chatId, $draft, $link);
                break;
            case 'method':
                $draft['method'] = TelegramRequestText::method($text);
                $this->next($chatId, $draft, $link);
                break;
            case 'period':
                $period = TelegramRequestText::statement($text)['period'];
                $draft['from'] = $period['from'] ?? null;
                $draft['to'] = $period['to'] ?? null;
                $this->next($chatId, $draft, $link);
                break;
            case 'confirm':
                TelegramRequestText::comparable($text) === 'تاكيد' ? $this->confirm($chatId, $draft, $link) : $this->next($chatId, $draft, $link);
                break;
            default:
                $this->next($chatId, $draft, $link);
        }

        return true;
    }

    /** @param array<string, mixed> $callback A press on a button under one of the bot's messages. */
    public function press(array $callback): void
    {
        $this->telegram->call('answerCallbackQuery', ['callback_query_id' => (string) ($callback['id'] ?? '')]);
        $message = $callback['message'] ?? null;
        $data = explode(':', (string) ($callback['data'] ?? ''), 4);
        if (! isset($message['chat']['id']) || ($message['chat']['type'] ?? 'private') !== 'private' || count($data) < 3 || $data[0] !== 'v') {
            return;
        }
        $chatId = (string) $message['chat']['id'];
        [, $id, $action] = $data;
        $value = $data[3] ?? '';
        // A pressed message keeps its text and loses its buttons.
        if (isset($message['message_id'])) {
            $this->telegram->call('editMessageReplyMarkup', ['chat_id' => $chatId, 'message_id' => $message['message_id']]);
        }

        $draft = $this->draft($chatId);
        if (! $draft || $draft['id'] !== $id) {
            $this->telegram->sendTo($chatId, 'هذا الطلب انتهى أو تم تنفيذه من قبل. ابدأ طلباً جديداً من الأزرار بالأسفل.', self::KEYBOARD);

            return;
        }
        if ($action === 'no') {
            $this->cancel($chatId);

            return;
        }
        if ($action === 's') {
            $draft['link_id'] = (int) $value;
        }
        $link = $this->link($chatId, $draft);
        if (! $link) {
            $this->refuse($chatId, 'لم يعد هذا الحساب مربوطاً بالمتجر.');

            return;
        }

        switch ($action) {
            case 's':
                $this->read($chatId, $draft, $link);

                return;
            case 'ok':
                $draft['step'] === 'confirm' ? $this->confirm($chatId, $draft, $link) : $this->next($chatId, $draft, $link);

                return;
            case 'p':
                $draft['party_id'] = (int) $value;
                break;
            case 'c':
                $draft['category'] = Payment::EXPENSE_CATEGORIES[(int) $value] ?? null;
                break;
            case 'm':
                $draft['method'] = isset(self::METHODS[$value]) ? $value : null;
                break;
            case 'b':
                $draft['branch_id'] = (int) $value;
                break;
            case 'r':
                $period = TelegramRequestText::period($value);
                $draft['from'] = $period['from'] ?? null;
                $draft['to'] = $period['to'] ?? null;
                break;
            case 'em':
                $draft['method'] = null;
                break;
            case 'eb':
                $this->askBranch($chatId, $draft, $this->staff($link));

                return;
        }
        $this->next($chatId, $draft, $link);
    }

    /**
     * Fills the draft from the words written after the request, once its store is known.
     *
     * @param  Draft  $draft
     */
    private function read(string $chatId, array $draft, TelegramLink $link): void
    {
        $user = $this->staff($link);
        $draft['link_id'] = $link->id;
        $isStatement = $draft['type'] === 'statement';
        if ($isStatement ? ReportingService::statementPartyTypes($user) === [] : $this->branchIds($user, $draft['type']) === []) {
            $this->refuse($chatId, 'لا تملك صلاحية هذا الأمر.');

            return;
        }

        $name = '';
        if ($isStatement) {
            ['name' => $name, 'period' => $period] = TelegramRequestText::statement($draft['text']);
            $draft['from'] = $period['from'] ?? null;
            $draft['to'] = $period['to'] ?? null;
        } elseif ($draft['type'] === 'expense') {
            $voucher = TelegramRequestText::voucher($draft['text'], fn (string $words): bool => TelegramRequestText::expenseCategory($words)['category'] !== null);
            ['category' => $draft['category'], 'rest' => $rest] = TelegramRequestText::expenseCategory($voucher['name']);
            $draft['amount'] = $voucher['amount'];
            $draft['method'] = $voucher['method'];
            $draft['notes'] = trim($rest.' '.$voucher['notes']) ?: null;
        } else {
            $voucher = TelegramRequestText::voucher($draft['text'], fn (string $words): bool => $this->parties($user, $draft['type'], $words)->isNotEmpty());
            $name = $voucher['name'];
            $draft['amount'] = $voucher['amount'];
            $draft['method'] = $voucher['method'];
            $draft['notes'] = $voucher['notes'];
        }
        // A sentence with an amount and no method means cash; the confirmation shows it and can change it.
        if ($draft['amount'] !== null) {
            $draft['method'] ??= 'cash';
        }

        $name === '' ? $this->next($chatId, $draft, $link) : $this->findParty($chatId, $draft, $link, $name);
    }

    /**
     * Takes the account when the name fits exactly one, and otherwise asks instead of guessing.
     *
     * @param  Draft  $draft
     */
    private function findParty(string $chatId, array $draft, TelegramLink $link, string $name): void
    {
        $parties = $this->parties($this->staff($link), $draft['type'], $name);
        if ($parties->count() === 1) {
            $draft['party_id'] = $parties->firstOrFail()->id;
            $this->next($chatId, $draft, $link);

            return;
        }
        if ($parties->isEmpty()) {
            $this->ask($chatId, $draft, 'party', "لا يوجد حساب يطابق «{$name}».\nاكتب جزءاً من الاسم أو رقم الهاتف.");

            return;
        }
        $this->ask($chatId, $draft, 'party', $parties->count() > self::MAX_CHOICES
            ? "وجدت {$parties->count()} حساباً، وهذه أولها. اختر واحداً أو اكتب الاسم بشكل أوضح:"
            : 'أي حساب تقصد؟', $parties->take(self::MAX_CHOICES)->mapWithKeys(fn (Party $party): array => ['p:'.$party->id => $party->name.($party->phone ? " — {$party->phone}" : '')])->all());
    }

    /**
     * Asks for the first part still missing, and for the confirmation once there is none.
     *
     * @param  Draft  $draft
     */
    private function next(string $chatId, array $draft, TelegramLink $link): void
    {
        $user = $this->staff($link);
        $title = self::TITLES[$draft['type']];
        if ($draft['type'] === 'expense') {
            if ($draft['category'] === null) {
                $this->ask($chatId, $draft, 'category', "{$title}\nما نوع المصروف؟",
                    collect(Payment::EXPENSE_CATEGORIES)->mapWithKeys(fn (string $category, int $index): array => ['c:'.$index => $category])->all(), 2);

                return;
            }
        } elseif (! $this->party($user, $draft)) {
            $draft['party_id'] = null;
            $this->ask($chatId, $draft, 'party', "{$title}\n".match ($draft['type']) {
                'receipt' => 'مِمّن استلمت؟', 'payment' => 'لمن الدفعة؟', default => 'لأي حساب؟',
            }.' اكتب جزءاً من الاسم أو رقم الهاتف.');

            return;
        }
        if ($draft['type'] === 'statement') {
            $draft['from'] === null || $draft['to'] === null
                ? $this->ask($chatId, $draft, 'period', "{$title}\nعن أي فترة؟ اختر، أو اكتب مثلاً: من 1/12 إلى 20/12",
                    collect(self::PERIODS)->mapWithKeys(fn (string $label, string $key): array => ['r:'.$key => $label])->all(), 2)
                : $this->sendStatement($chatId, $draft, $user);

            return;
        }
        if ($draft['amount'] === null) {
            $this->ask($chatId, $draft, 'amount', "{$title}\nكم المبلغ؟");

            return;
        }
        if ($draft['method'] === null) {
            $this->ask($chatId, $draft, 'method', "{$title}\nطريقة الدفع؟",
                collect(self::METHODS)->mapWithKeys(fn (string $label, string $key): array => ['m:'.$key => $label])->all(), 2);

            return;
        }
        $branchIds = $this->branchIds($user, $draft['type']);
        if ($branchIds === []) {
            $this->refuse($chatId, 'لا تملك صلاحية هذا الأمر.');

            return;
        }
        if (! in_array($draft['branch_id'], $branchIds, true)) {
            $home = $user->homeBranchId();
            $draft['branch_id'] = count($branchIds) === 1 ? $branchIds[0] : (in_array($home, $branchIds, true) ? $home : null);
        }
        if ($draft['branch_id'] === null) {
            $this->askBranch($chatId, $draft, $user);

            return;
        }
        $this->askConfirmation($chatId, $draft, $user, count($branchIds) > 1);
    }

    /** @param Draft $draft */
    private function askBranch(string $chatId, array $draft, User $user): void
    {
        $draft['branch_id'] = null;
        $this->ask($chatId, $draft, 'branch', self::TITLES[$draft['type']]."\nفي أي فرع؟",
            Branch::withoutGlobalScopes()->whereKey($this->branchIds($user, $draft['type']))->orderBy('id')->get()
                ->mapWithKeys(fn (Branch $branch): array => ['b:'.$branch->id => (string) $branch->name])->all());
    }

    /** @param Draft $draft */
    private function askConfirmation(string $chatId, array $draft, User $user, bool $canChangeBranch): void
    {
        $party = $this->party($user, $draft);
        $lines = [
            self::TITLES[$draft['type']],
            'المتجر: '.Tenant::query()->whereKey($user->tenant_id)->value('name').' — '.Branch::withoutGlobalScopes()->whereKey($draft['branch_id'])->value('name'),
            $party ? 'الحساب: '.$party->name : 'نوع المصروف: '.$draft['category'],
            'المبلغ: '.number_format((float) $draft['amount'], 2),
            'طريقة الدفع: '.self::METHODS[(string) $draft['method']],
        ];
        if ($draft['notes'] !== null) {
            $lines[] = 'البيان: '.$draft['notes'];
        }
        if ($party) {
            $balance = (float) $party->current_balance;
            $direction = $draft['type'] === 'receipt' ? $party->saleBalanceDirection() : $party->purchaseBalanceDirection();
            $lines[] = 'الرصيد قبل: '.$this->balance($party, $balance);
            $lines[] = 'الرصيد بعد: '.$this->balance($party, $balance - $direction * (float) $draft['amount']);
        }
        $this->ask($chatId, $draft, 'confirm', implode("\n", $lines)."\n\nهل أحفظ السند؟",
            ['ok' => '✅ تأكيد', 'no' => '❌ إلغاء', 'em' => '💳 تغيير طريقة الدفع'] + ($canChangeBranch ? ['eb' => '🏬 تغيير الفرع'] : []), 2);
    }

    /**
     * Saves the voucher, checking the permission and the branch again at this moment.
     *
     * @param  Draft  $draft
     */
    private function confirm(string $chatId, array $draft, TelegramLink $link): void
    {
        $user = $this->staff($link);
        $isExpense = $draft['type'] === 'expense';
        if (! in_array($draft['branch_id'], $this->branchIds($user, $draft['type']), true) || $draft['amount'] === null || $draft['method'] === null
            || ($isExpense ? $draft['category'] === null : ! $this->party($user, $draft))) {
            $this->next($chatId, $draft, $link);

            return;
        }
        // Two presses at the same moment both reach here: only the first one may save.
        $lock = 'telegram-voucher:'.$draft['id'];
        if (! Cache::add($lock, true, now()->addDay())) {
            return;
        }

        try {
            // The audit log names the signed-in user.
            Auth::setUser($user);
            $payment = $draft['type'] === 'receipt'
                ? $this->vouchers->receipt($user, $draft['branch_id'], $draft['party_id'], $draft['amount'], $draft['method'], now(), $draft['notes'])
                : $this->vouchers->payment($user, $draft['branch_id'], $draft['party_id'], $draft['category'], $draft['amount'], $draft['method'], now(), $draft['notes']);
        } catch (Throwable $exception) {
            Cache::forget($lock);
            if (! $exception instanceof ModelNotFoundException) {
                report($exception);
            }
            $this->telegram->sendTo($chatId, 'لم يُحفظ السند بسبب خطأ. أعد المحاولة، وإن تكرر الخطأ فسجّله من النظام.');

            return;
        } finally {
            Auth::forgetUser();
        }

        Cache::forget($this->key($chatId));
        $party = $payment->party;
        $this->telegram->sendTo($chatId, '✅ تم حفظ '.Str::after(self::TITLES[$draft['type']], ' ')." رقم {$payment->voucher_number}\n"
            .$payment->accountName().': '.number_format((float) $payment->amount, 2)
            .($party ? "\nالرصيد الآن: ".$this->balance($party, (float) $party->current_balance) : ''), self::KEYBOARD);
    }

    /** @param Draft $draft */
    private function sendStatement(string $chatId, array $draft, User $user): void
    {
        $party = $this->party($user, $draft);
        Cache::forget($this->key($chatId));
        try {
            $sent = $party && $this->notifier->staffStatement($user, $party, $chatId, (string) $draft['from'], (string) $draft['to']);
        } catch (HttpExceptionInterface) {
            $this->telegram->sendTo($chatId, 'لا تملك صلاحية كشف هذا الحساب.');

            return;
        }
        if (! $sent) {
            $this->telegram->sendTo($chatId, 'تعذّر إرسال كشف الحساب. أعد المحاولة بعد قليل.');
        }
    }

    /**
     * The accounts whose name has every written word, or whose phone or code is the text. Words that only
     * introduce a name («لشركة النور») are dropped when nothing fits with them.
     *
     * @return Collection<int, Party>
     */
    private function parties(User $user, string $type, string $search): Collection
    {
        $search = TelegramRequestText::comparable($search);
        if ($search === '') {
            return collect();
        }
        $parties = $this->partyQuery($user, $type)->orderBy('name')->get(['id', 'name', 'phone', 'code'])
            ->each(fn (Party $party) => $party->setAttribute('search_name', TelegramRequestText::comparable((string) $party->name)));
        $exact = $parties->filter(fn (Party $party): bool => in_array($search, [$party->phone, Str::lower((string) $party->code)], true));
        if ($exact->isNotEmpty()) {
            return $exact->values()->toBase();
        }

        $withoutPrefix = (string) preg_replace(['/^لل/u', '/^ل(?=\p{L}{3})/u'], ['ال', ''], $search, 1);
        $withoutTitle = trim((string) preg_replace('/^(?:ال)?(?:شركه|محل|زبون|مورد|سيد)(?:\s+|$)/u', '', $withoutPrefix));
        foreach (array_unique([$search, $withoutPrefix, $withoutTitle]) as $attempt) {
            $words = array_filter(explode(' ', $attempt), fn (string $word): bool => $word !== '');
            $found = $words === [] ? collect() : $parties->filter(fn (Party $party): bool => Str::containsAll($party->getAttribute('search_name'), $words));
            if ($found->isNotEmpty()) {
                // The account named exactly so comes first.
                return $found->sortBy(fn (Party $party): int => $party->getAttribute('search_name') === $attempt ? 0 : 1)->values()->toBase();
            }
        }

        return collect();
    }

    /** @param Draft $draft */
    private function party(User $user, array $draft): ?Party
    {
        return $draft['party_id'] ? $this->partyQuery($user, $draft['type'])->find($draft['party_id']) : null;
    }

    /**
     * Vouchers go to active accounts, as on the web; statements to the account types the employee may open.
     *
     * @return Builder<Party>
     */
    private function partyQuery(User $user, string $type): Builder
    {
        $query = Party::query()->where('tenant_id', $user->tenant_id);

        return $type === 'statement'
            ? $query->whereIn('type', ReportingService::statementPartyTypes($user))
            : $query->where('is_active', true)->whereIn('type', ['customer', 'supplier', 'both']);
    }

    /** @return list<int> The branches where the employee works and may write this voucher. */
    private function branchIds(User $user, string $type): array
    {
        return array_values(array_filter($user->workingBranchIds(), fn (int $branchId): bool => $user->hasPermission(self::PERMISSIONS[$type], $branchId)));
    }

    /** A supplier's positive balance is what we owe them; any other account's is what they owe us. */
    private function balance(Party $party, float $balance): string
    {
        $balance = round($balance, 2);
        if (abs($balance) < 0.005) {
            return '0.00';
        }

        return number_format(abs($balance), 2).(($balance > 0) === ($party->type !== 'supplier') ? ' (لنا)' : ' (علينا)');
    }

    /** @return Collection<int, TelegramLink> The stores this chat belongs to an active employee of. */
    private function staffLinks(string $chatId): Collection
    {
        return TelegramLink::query()->where('chat_id', $chatId)->whereNotNull('user_id')->with('user')->orderBy('id')->get()
            ->filter(fn (TelegramLink $link): bool => $link->user instanceof User && $link->user->tenant_id !== null
                && (int) $link->user->tenant_id === (int) $link->tenant_id && $link->user->canAccessApplication())
            ->values()->toBase();
    }

    /**
     * The draft's store link, only while it still belongs to this chat.
     *
     * @param  Draft  $draft
     */
    private function link(string $chatId, array $draft): ?TelegramLink
    {
        return $this->staffLinks($chatId)->firstWhere('id', $draft['link_id']);
    }

    private function staff(TelegramLink $link): User
    {
        return $link->user ?? throw new ModelNotFoundException;
    }

    /** @return Draft|null */
    private function draft(string $chatId): ?array
    {
        /** @var Draft|null $draft */
        $draft = Cache::get($this->key($chatId));

        return $draft;
    }

    private function key(string $chatId): string
    {
        return 'telegram-draft:'.$chatId;
    }

    /**
     * Keeps the draft at a step and sends its question, with a button for each choice.
     *
     * @param  Draft  $draft
     * @param  array<string, string>  $choices  button action => label
     */
    private function ask(string $chatId, array $draft, string $step, string $text, array $choices = [], int $perRow = 1): void
    {
        $draft['step'] = $step;
        Cache::put($this->key($chatId), $draft, now()->addMinutes(self::DRAFT_MINUTES));
        if (! isset($choices['no'])) {
            $choices['no'] = '❌ إلغاء';
        }
        $buttons = collect($choices)->map(fn (string $label, string $action): array => ['text' => Str::limit($label, 60), 'callback_data' => "v:{$draft['id']}:{$action}"]);
        $this->telegram->sendTo($chatId, $text, ['inline_keyboard' => $buttons->values()->chunk(max(1, $perRow))->map->values()->values()->toArray()]);
    }

    private function cancel(string $chatId): void
    {
        $this->refuse($chatId, 'تم الإلغاء، ولم يُحفظ شيء.');
    }

    private function refuse(string $chatId, string $text): void
    {
        Cache::forget($this->key($chatId));
        $this->telegram->sendTo($chatId, $text, self::KEYBOARD);
    }
}
