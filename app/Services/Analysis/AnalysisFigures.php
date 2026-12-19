<?php

namespace App\Services\Analysis;

use App\Enums\AnalysisKind;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * The figures an analysis is drafted from: whose they are, the days they
 * cover and the tables themselves. The same tables go to the AI and stay
 * with the note, so whoever checks it sees what the AI saw.
 */
final readonly class AnalysisFigures
{
    /**
     * @param  Workspace|null  $workspace  null when they cover every client
     * @param  list<array{heading: string, columns: list<string>, rows: list<list<string|int|float|null>>}>  $tables
     */
    public function __construct(
        public AnalysisKind $kind,
        public string $title,
        public ?Workspace $workspace,
        public ?Model $subject,
        public array $tables,
        public ?CarbonImmutable $from = null,
        public ?CarbonImmutable $until = null,
    ) {}

    /**
     * Whether there is anything to analyse.
     */
    public function isEmpty(): bool
    {
        return $this->tables === [];
    }

    /**
     * The tables as text: a heading, the columns and one line per row, with
     * a dash where there is no figure. Angle brackets are left out, so no
     * name can pass for the end of the figures.
     */
    public function toText(): string
    {
        $cell = fn (string|int|float|null $value): string => $value === null || $value === '' ? '—' : (string) preg_replace('/[\s|<>]+/u', ' ', (string) $value);

        return collect($this->tables)
            ->map(fn (array $table): string => $table['heading']."\n".collect([$table['columns'], ...$table['rows']])
                ->map(fn (array $row): string => implode(' | ', array_map($cell, $row)))
                ->implode("\n"))
            ->implode("\n\n");
    }
}
