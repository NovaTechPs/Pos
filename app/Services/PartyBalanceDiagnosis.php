<?php

namespace App\Services;

use App\Models\Party;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Finds the customers and suppliers whose stored balance (the accounts list) differs from their
 * statement, and for each one the documents the stored balance seems to have missed: those after
 * the last statement line whose running balance still equals the stored balance.
 */
class PartyBalanceDiagnosis
{
    /** The documents listed under each party at most. */
    public const SUSPECTS = 8;

    /** Statement line kinds (source_order in the ledger) and the table each one comes from. */
    private const SOURCES = [1 => 'orders', 6 => 'orders', 5 => 'payments', 3 => 'purchases', 7 => 'purchases'];

    /**
     * @return list<array{id: int, name: string, type: string, stored: float, statement: float, difference: float,
     *     matched: bool, suspects: list<array<string, mixed>>}>
     */
    public function mismatches(int $tenantId, ?User $fallback = null): array
    {
        $ledger = $this->ledger($tenantId, $fallback);
        if (! $ledger) {
            return [];
        }
        $statements = $ledger->partyLedgerBalances();
        $rows = [];
        Party::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('deleted_at')->orderBy('name')
            ->get(['id', 'name', 'type', 'current_balance'])
            ->each(function (Party $party) use ($statements, $ledger, &$rows): void {
                $stored = round((float) $party->current_balance, 2);
                $statement = round((float) ($statements[$party->id] ?? 0), 2);
                if (abs($statement - $stored) < 0.005) {
                    return;
                }
                [$matched, $suspects] = $this->suspects($ledger, (int) $party->id, $stored);
                $rows[] = ['id' => (int) $party->id, 'name' => (string) $party->name, 'type' => (string) $party->type,
                    'stored' => $stored, 'statement' => $statement, 'difference' => round($statement - $stored, 2),
                    'matched' => $matched, 'suspects' => $suspects];
            });

        return $rows;
    }

    /**
     * Sets a party's stored balance to its statement, keeping the previous balance in party_balance_corrections.
     */
    public function correct(int $tenantId, int $partyId, ?User $fallback = null, string $reason = 'balance-check-page'): float
    {
        $ledger = $this->ledger($tenantId, $fallback);
        abort_unless($ledger !== null, 403);

        return DB::transaction(function () use ($ledger, $tenantId, $partyId, $reason): float {
            $party = Party::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereNull('deleted_at')->lockForUpdate()->findOrFail($partyId);
            $previous = round((float) $party->current_balance, 2);
            $party->current_balance = $ledger->partyLedgerBalance($party->id);
            $party->save();
            DB::table('party_balance_corrections')->insert([
                'tenant_id' => $tenantId, 'party_id' => $party->id, 'previous_balance' => $previous,
                'corrected_balance' => $party->current_balance, 'reason' => $reason, 'created_at' => now(),
            ]);

            return round((float) $party->current_balance, 2);
        });
    }

    /** The statement of the whole store, read as its owner so every branch is included. */
    private function ledger(int $tenantId, ?User $fallback): ?ReportingService
    {
        $owner = User::query()->where('tenant_id', $tenantId)->where('is_owner', true)->first() ?? $fallback;

        return $owner ? new ReportingService($owner, null, false) : null;
    }

    /**
     * The statement lines after the last one whose balance equals the stored balance (or after the
     * opening balance), newest last, with who saved each document, when and from which device.
     *
     * @return array{0: bool, 1: list<array<string, mixed>>}
     */
    private function suspects(ReportingService $ledger, int $partyId, float $stored): array
    {
        ['opening' => $opening, 'lines' => $lines] = $ledger->partyLedgerLines($partyId);
        $after = null;
        for ($index = count($lines) - 1; $index >= 0; $index--) {
            if (abs((float) $lines[$index]->balance - $stored) < 0.005) {
                $after = $index;
                break;
            }
        }
        if ($after === null && abs($opening - $stored) < 0.005) {
            $after = -1;
        }
        $matched = $after !== null;
        $picked = $matched ? array_slice($lines, $after + 1, self::SUSPECTS) : array_slice($lines, -self::SUSPECTS);

        return [$matched, $this->describe($ledger->tenantId, $picked)];
    }

    /**
     * @param  list<\stdClass>  $lines
     * @return list<array<string, mixed>>
     */
    private function describe(int $tenantId, array $lines): array
    {
        $details = [];
        foreach (array_unique(array_values(self::SOURCES)) as $table) {
            $ids = collect($lines)->filter(fn (\stdClass $line): bool => (self::SOURCES[(int) $line->source_order] ?? null) === $table)
                ->pluck('source_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
            if ($ids === []) {
                continue;
            }
            $columns = ["{$table}.id", "{$table}.created_at", "{$table}.updated_at", 'users.name as user_name'];
            if ($table !== 'payments') {
                $columns[] = "{$table}.created_device";
            }
            if ($table === 'orders') {
                $columns[] = 'orders.type as order_type';
            }
            $details[$table] = DB::table($table)->leftJoin('users', 'users.id', '=', "{$table}.created_by")
                ->where("{$table}.tenant_id", $tenantId)->whereIn("{$table}.id", $ids)->get($columns)->keyBy('id');
        }

        return array_map(function (\stdClass $line) use ($details): array {
            $table = self::SOURCES[(int) $line->source_order] ?? null;
            $row = $table ? ($details[$table][(int) $line->source_id] ?? null) : null;
            $amount = round((float) $line->amount, 2);

            return [
                'date' => substr((string) $line->event_date, 0, 10),
                'reference' => (string) ($line->reference ?? ''),
                'description' => (string) $line->description,
                'debit' => $amount > 0 ? $amount : 0.0,
                'credit' => $amount < 0 ? -$amount : 0.0,
                'balance' => (float) $line->balance,
                'saved_at' => $row?->created_at ? substr((string) $row->created_at, 0, 16) : null,
                'edited' => $row && $row->updated_at && $row->created_at && strtotime((string) $row->updated_at) - strtotime((string) $row->created_at) > 60,
                'user' => $row?->user_name,
                'device' => $row->created_device ?? null,
                'order_id' => $table === 'orders' ? (int) $line->source_id : null,
                'order_type' => $row->order_type ?? null,
            ];
        }, $lines);
    }
}
