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
     * @return array<string, list<string>> the date-time columns rewritten, by table
     */
    public function shift(string $fromTimezone, string $toTimezone): array
    {
        if ((new DateTimeZone($fromTimezone))->getName() === (new DateTimeZone($toTimezone))->getName()) {
            return [];
        }

        $shifted = [];

        foreach ($this->timeColumns() as $table => $columns) {
            $grammar = DB::connection()->getQueryGrammar();
            $assignments = collect($columns)
                ->map(fn (string $column): string => $grammar->wrap($column).' = '.$this->shiftedExpression($grammar->wrap($column), $fromTimezone, $toTimezone))
                ->implode(', ');

            // One statement per table, so no column is changed twice or touched by an "on update" default.
            DB::statement('UPDATE '.$grammar->wrapTable($table).' SET '.$assignments);
            $shifted[$table] = $columns;
        }

        return $shifted;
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

            $tableColumns = collect(Schema::getColumns($table))
                ->filter(fn (array $column): bool => in_array(strtolower((string) $column['type_name']), self::TIME_TYPES, true))
                ->pluck('name')
                ->values()
                ->all();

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

        foreach ($periods as $index => $period) {
            if ($index === array_key_last($periods)) {
                break;
            }
            $cases .= " WHEN {$column} < '{$periods[$index + 1]['starts']}' THEN ".$this->addSeconds($column, $period['seconds']);
        }

        return "CASE WHEN {$column} IS NULL THEN NULL{$cases} ELSE ".$this->addSeconds($column, $periods[array_key_last($periods)]['seconds']).' END';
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
