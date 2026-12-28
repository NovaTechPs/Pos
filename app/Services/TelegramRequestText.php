<?php

namespace App\Services;

use App\Models\Payment;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Reads the short Arabic sentences staff send the Telegram bot: «قبض النور 500», «صرف الأمل 300 شيك»,
 * «مصروف كهرباء 150», «كشف النور من 1/12». Fixed patterns only, nothing is guessed: what a sentence
 * does not say stays null, and the bot asks for it.
 */
class TelegramRequestText
{
    /** What can be asked for => the words that start it. */
    private const VERBS = [
        'receipt' => 'قبض|\/receipt',
        'payment' => 'صرف|دفع|\/payment',
        'expense' => 'مصروف|مصاريف|\/expense',
        'statement' => 'كشف(?:[\s_]+حساب)?|\/statement',
    ];

    private const METHODS = [
        'cash' => ['نقدي', 'نقدا', 'نقد', 'كاش'],
        'cheque' => ['شيك', 'شيكات', 'بشيك'],
        'card' => ['بطاقه', 'فيزا'],
        'bank_transfer' => ['تحويل', 'حواله'],
    ];

    private const AMOUNT = '/(?<=^|\s)(\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?|\d+(?:\.\d{1,2})?)(?=\s|$|₪)/u';

    /** The largest amount the payments table holds is 9,999,999,999.99; anything near it is a typing mistake. */
    private const MAX_AMOUNT = 99999999;

    /** Western digits and separators, single spaces, no leading emoji (the keyboard's buttons have one). */
    public static function clean(string $text): string
    {
        $text = strtr($text, array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫٬ـ'), [...range(0, 9), ...range(0, 9), '.', ',', '']));
        $text = (string) preg_replace('/^[^\p{L}\p{N}\/\-]+/u', '', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** A name for comparing: the spellings of alef, ta marbuta and ya that people mix are made one. */
    public static function comparable(string $text): string
    {
        $text = (string) preg_replace('/[\x{064B}-\x{0652}]/u', '', self::clean($text));

        return Str::lower(strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']));
    }

    /** @return array{type: 'receipt'|'payment'|'expense'|'statement', rest: string}|null What is asked for, and the words after it. */
    public static function request(string $text): ?array
    {
        $text = self::clean($text);
        foreach (self::VERBS as $type => $verbs) {
            if (preg_match('/^(?:(?:اعمل|اعملي|سجل|سجلي|بدي|[أا]ريد)\s+)?(?:سند\s+)?(?:'.$verbs.')(?:\s+(.*))?$/u', $text, $match)) {
                return ['type' => $type, 'rest' => trim($match[1] ?? '')];
            }
        }

        return null;
    }

    /**
     * Splits «name amount method notes», or «amount من name». A name may hold a number («محل 7 نجوم 500»),
     * so the last number whose preceding words are a known name is the amount.
     *
     * @param  Closure(string): bool  $isKnown
     * @return array{name: string, amount: ?string, method: ?string, notes: ?string}
     */
    public static function voucher(string $text, Closure $isKnown): array
    {
        $text = self::clean($text);
        preg_match_all(self::AMOUNT, $text, $matches, PREG_OFFSET_CAPTURE);
        $splits = array_map(fn (array $match): array => [
            'name' => trim(substr($text, 0, $match[1])), 'amount' => $match[0], 'after' => trim(substr($text, $match[1] + strlen($match[0]))),
        ], $matches[1]);
        if ($splits === []) {
            return ['name' => $text, 'amount' => null, 'method' => null, 'notes' => null];
        }

        $split = $splits[0];
        foreach (array_reverse($splits) as $candidate) {
            if ($candidate['name'] !== '' && $isKnown($candidate['name'])) {
                $split = $candidate;
                break;
            }
        }
        $after = trim((string) preg_replace('/^(?:₪|شيكل|شيقل)(?=\s|$)/u', '', $split['after']));
        $words = $after === '' ? [] : explode(' ', $after);
        $method = null;
        // The method is the first or the last word after the amount; any other word is part of the note.
        foreach (array_unique([0, max(0, count($words) - 1)]) as $position) {
            if (isset($words[$position]) && ($method = self::method($words[$position]))) {
                unset($words[$position]);
                break;
            }
        }
        $after = implode(' ', $words);
        if ($split['name'] === '') {
            return ['name' => (string) preg_replace('/^(?:من|[إا]لى)\s+/u', '', $after), 'amount' => self::amount($split['amount']), 'method' => $method, 'notes' => null];
        }

        return ['name' => $split['name'], 'amount' => self::amount($split['amount']), 'method' => $method, 'notes' => $after !== '' ? $after : null];
    }

    /** The whole text as a positive amount with two decimals, or null when it is not clearly one. */
    public static function amount(string $text): ?string
    {
        $text = trim((string) preg_replace('/\s*(?:₪|شيكل|شيقل)$/u', '', self::clean($text)));
        if (! preg_match(self::AMOUNT, $text, $match) || $match[1] !== $text) {
            return null;
        }
        $amount = (float) str_replace(',', '', $text);

        return $amount >= 0.01 && $amount <= self::MAX_AMOUNT ? number_format($amount, 2, '.', '') : null;
    }

    /** @return 'cash'|'cheque'|'card'|'bank_transfer'|null */
    public static function method(string $word): ?string
    {
        foreach (self::METHODS as $method => $words) {
            if (in_array(self::comparable($word), $words, true)) {
                return $method;
            }
        }

        return null;
    }

    /**
     * The expense type the text starts with, and the words left after it.
     *
     * @return array{category: ?string, rest: string}
     */
    public static function expenseCategory(string $text): array
    {
        $text = self::clean($text);
        foreach (Payment::EXPENSE_CATEGORIES as $category) {
            $words = count(explode(' ', $category));
            $start = implode(' ', array_slice(explode(' ', $text), 0, $words));
            if (self::comparable($start) === self::comparable($category)) {
                return ['category' => $category, 'rest' => trim(mb_substr($text, mb_strlen($start)))];
            }
        }

        return ['category' => null, 'rest' => $text];
    }

    /**
     * Splits «name period». The period is null when the text names none, or one that is not a real date.
     *
     * @return array{name: string, period: array{from: string, to: string}|null}
     */
    public static function statement(string $text): array
    {
        $text = self::clean($text);
        $date = '\d{1,2}[\/\-]\d{1,2}(?:[\/\-]\d{4})?|\d{4}-\d{1,2}-\d{1,2}';
        if (preg_match('/^(.*?)\s*من\s+('.$date.'|(?:[أا]ول|بداي[ةه])\s+(?:الشهر|السن[ةه]))(?:\s+(?:[إا]لى|حتى|ل)\s*('.$date.'|اليوم))?$/u', $text, $match)) {
            $from = match (true) {
                str_ends_with($match[2], 'الشهر') => today()->startOfMonth()->toDateString(),
                ! preg_match('/\d/', $match[2]) => today()->startOfYear()->toDateString(),
                default => self::date($match[2]),
            };
            $to = isset($match[3]) && $match[3] !== 'اليوم' ? self::date($match[3]) : today()->toDateString();

            return ['name' => trim($match[1]), 'period' => $from && $to && $from <= $to ? ['from' => $from, 'to' => $to] : null];
        }
        if (preg_match('/^(.*?)\s*(هذا الشهر|الشهر الماضي|هذه السن[ةه])$/u', $text, $match)) {
            return ['name' => trim($match[1]), 'period' => self::period(match ($match[2]) {
                'هذا الشهر' => 'month', 'الشهر الماضي' => 'last', default => 'year',
            })];
        }

        return ['name' => $text, 'period' => null];
    }

    /** @return array{from: string, to: string}|null The dates of a period button. */
    public static function period(string $key): ?array
    {
        $today = today()->toDateString();

        return match ($key) {
            'month' => ['from' => today()->startOfMonth()->toDateString(), 'to' => $today],
            'last' => ['from' => today()->subMonthNoOverflow()->startOfMonth()->toDateString(), 'to' => today()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'quarter' => ['from' => today()->subMonthsNoOverflow(2)->startOfMonth()->toDateString(), 'to' => $today],
            'year' => ['from' => today()->startOfYear()->toDateString(), 'to' => $today],
            default => null,
        };
    }

    /** Day/month, with the latest year in which it is not in the future when none is written. */
    private static function date(string $text): ?string
    {
        $parts = array_map(intval(...), preg_split('/[\/\-]/', $text) ?: []);
        if (count($parts) === 3 && $parts[0] > 31) {
            $parts = array_reverse($parts);
        }
        [$day, $month] = $parts;
        $year = $parts[2] ?? today()->year;
        if (! isset($parts[2]) && checkdate($month, $day, $year) && Carbon::create($year, $month, $day)?->isAfter(today())) {
            $year--;
        }

        return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }
}
