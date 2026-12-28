<?php

namespace App\Services;

use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rewrites every saved date-time of the database from one timezone to another, so the times
 * written while the application ran on UTC read as the same moments once it runs on local time.
 * Each value moves by the offset in force at that moment, summer time included. Date-only
 * columns are left as they are.
 */
class StoredTimeShift
{
    private const TIME_TYPES = ['datetime', 'timestamp', 'timestamptz', 'datetime2', 'datetimeoffset'];

    private const SKIPPED_TABLES = ['migrations'];

    /**
     * @param  string|null  $savedBefore  only values below this one (as saved, "Y-m-d H:i:s") move: values
     *                                    written after the application already ran on the new timezone stay
     * @return array<string, list<string>> the date-time columns rewritten, by table
     */
    public function shift(string $fromTimezone, string $toTimezone, ?string $savedBefore = null): array
    {
        if ($savedBefore !== null) {
            $cutoff = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $savedBefore);
            if ($cutoff === false || $cutoff->format('Y-m-d H:i:s') !== $savedBefore) {
                throw new \InvalidArgumentException('savedBefore must be written as Y-m-d H:i:s.');
            }
        }

        if ((new DateTimeZone($fromTimezone))->getName() === (new DateTimeZone($toTimezone))->getName()) {
            return [];
        }

        $shifted = [];

        foreach ($this->timeColumns() as $table => $columns) {
            $grammar = DB::connection()->getQueryGrammar();
            $assignments = collect($columns)
                ->map(function (string $column) use ($grammar, $fromTimezone, $toTimezone, $savedBefore): string {
                    $wrapped = $grammar->wrap($column);
                    $shiftedValue = $this->shiftedExpression($wrapped, $fromTimezone, $toTimezone);

                    return $wrapped.' = '.($savedBefore === null ? $shiftedValue : "CASE WHEN {$wrapped} < '{$savedBefore}' THEN {$shiftedValue} ELSE {$wrapped} END");
                })
                ->implode(', ');

            // One statement per table, so no column is changed twice or touched by an "on update" default.
            $this->withoutTriggers($table, fn () => DB::statement('UPDATE '.$grammar->wrapTable($table).' SET '.$assignments));
            $shifted[$table] = $columns;
        }

        return $shifted;
    }

    /**
     * Runs the update with the table's own triggers off: the guards that keep stock movements
     * unchangeable and check every edited row are for business changes, not for moving a time.
     * PostgreSQL turns them off inside the migration's transaction; MySQL and SQLite cannot, so
     * their update triggers are dropped and created again as they were.
     *
     * @param  \Closure(): mixed  $update
     */
    private function withoutTriggers(string $table, \Closure $update): void
    {
        $connection = DB::connection();
        $wrappedTable = $connection->getQueryGrammar()->wrapTable($table);

        if ($connection->getDriverName() === 'pgsql') {
            $connection->statement("ALTER TABLE {$wrappedTable} DISABLE TRIGGER USER");
            $update();
            $connection->statement("ALTER TABLE {$wrappedTable} ENABLE TRIGGER USER");

            return;
        }

        $definitions = $this->updateTriggerDefinitions($table);
        foreach (array_keys($definitions) as $trigger) {
            $connection->getPdo()->exec('DROP TRIGGER IF EXISTS '.$connection->getQueryGrammar()->wrap($trigger));
        }

        try {
            $update();
        } finally {
            foreach ($definitions as $definition) {
                $connection->getPdo()->exec($definition);
            }
        }
    }

    /**
     * The CREATE statements of the table's UPDATE triggers, by trigger name (MySQL and SQLite).
     *
     * @return array<string, string>
     */
    private function updateTriggerDefinitions(string $table): array
    {
        $connection = DB::connection();

        return match ($connection->getDriverName()) {
            'sqlite' => collect($connection->select("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ?", [$table]))
                ->filter(fn (\stdClass $trigger): bool => (bool) preg_match('/\b(BEFORE|AFTER|INSTEAD\s+OF)\s+UPDATE\b/i', (string) $trigger->sql))
                ->mapWithKeys(fn (\stdClass $trigger): array => [$trigger->name => (string) $trigger->sql])
                ->all(),
            'mysql', 'mariadb' => collect($connection->select('SELECT TRIGGER_NAME AS name FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ? AND EVENT_MANIPULATION = ?', [$table, 'UPDATE']))
                ->mapWithKeys(function (\stdClass $trigger) use ($connection): array {
                    $created = (array) $connection->selectOne('SHOW CREATE TRIGGER '.$connection->getQueryGrammar()->wrap($trigger->name));

                    return [$trigger->name => preg_replace('/^CREATE\s+DEFINER\s*=\s*\S+\s+/i', 'CREATE ', (string) $created['SQL Original Statement'])];
                })
                ->all(),
            default => [],
        };
    }

    /**
     * @return array<string, list<string>>
     */
    private function timeColumns(): array
    {
        $columns = [];

        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $table) {
            if (in_array($table, self::SKIPPED_TABLES, true)) {
                continue;
            }

            $tableColumns = [];
            foreach (Schema::getColumns($table) as $column) {
                if (in_array(strtolower((string) $column['type_name']), self::TIME_TYPES, true)) {
                    $tableColumns[] = $column['name'];
                }
            }

            if ($tableColumns !== []) {
                $columns[$table] = $tableColumns;
            }
        }

        return $columns;
    }

    /**
     * A CASE over the periods between offset changes, compared on the value as saved.
     */
    private function shiftedExpression(string $column, string $fromTimezone, string $toTimezone): string
    {
        $periods = $this->periods($fromTimezone, $toTimezone);
        $cases = '';
        $seconds = 0;

        foreach ($periods as $index => $period) {
            $seconds = $period['seconds'];
            if (isset($periods[$index + 1])) {
                $cases .= " WHEN {$column} < '{$periods[$index + 1]['starts']}' THEN ".$this->addSeconds($column, $seconds);
            }
        }

        return "CASE WHEN {$column} IS NULL THEN NULL{$cases} ELSE ".$this->addSeconds($column, $seconds).' END';
    }

    /**
     * The seconds to add in each period, each period starting at a value written in the old timezone.
     *
     * @return list<array{starts: string, seconds: int}>
     */
    private function periods(string $fromTimezone, string $toTimezone): array
    {
        $from = new DateTimeZone($fromTimezone);
        $to = new DateTimeZone($toTimezone);
        $begin = (new \DateTimeImmutable('2000-01-01 00:00:00', $from))->getTimestamp();
        $end = (new \DateTimeImmutable('2045-01-01 00:00:00', $from))->getTimestamp();

        $moments = collect([...$from->getTransitions($begin, $end), ...$to->getTransitions($begin, $end)])
            ->pluck('ts')->push($begin)->unique()->sort()->values();

        $periods = [];
        foreach ($moments as $moment) {
            $instant = (new \DateTimeImmutable('@'.$moment));
            $seconds = $to->getOffset($instant) - $from->getOffset($instant);
            $starts = $instant->setTimezone($from)->format('Y-m-d H:i:s');

            if ($periods !== [] && $periods[array_key_last($periods)]['seconds'] === $seconds) {
                continue;
            }
            $periods[] = ['starts' => $starts, 'seconds' => $seconds];
        }

        return $periods;
    }

    private function addSeconds(string $column, int $seconds): string
    {
        return match (DB::connection()->getDriverName()) {
            'sqlite' => "datetime({$column}, '".($seconds >= 0 ? '+' : '')."{$seconds} seconds')",
            'pgsql' => "{$column} + interval '{$seconds} seconds'",
            'sqlsrv' => "DATEADD(second, {$seconds}, {$column})",
            default => "DATE_ADD({$column}, INTERVAL {$seconds} SECOND)",
        };
    }
}
