<?php

namespace App\Exports;

use App\Models\Client;
use App\Models\IndividualCounsellingLog;
use App\Models\LogBookEntry;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithExportTemplate;
use Maatwebsite\Excel\Events\BeforeWriting;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Fills the practicum log book XLSX template (resources/templates/practicum-log-book.xlsx).
 * The SUMMARY sheet is all formulas over the weekly sheets, so only the cover,
 * client tracker and weekly sheets are written.
 */
class LogBookExport implements Export, WithEvents, WithExportTemplate
{
    use Exportable;

    private const FIRST_ENTRY_ROW = 5;

    private const LAST_ENTRY_ROW = 19;

    private const TRACKER_FIRST_ROW = 5;

    private const TRACKER_CLIENT_SLOTS = 10;

    private const TRACKER_SESSION_SLOTS = 4;

    /**
     * @var Collection<int, LogBookEntry>|null
     */
    private ?Collection $entries = null;

    /**
     * Anything the template cannot hold, so the export can warn instead of silently dropping it.
     *
     * @return array<int, string>
     */
    public function warnings(): array
    {
        $warnings = [];

        $outOfRange = $this->entries()->filter(fn (LogBookEntry $entry): bool => $entry->week === null || $entry->week > config('practicum.weeks'));

        if ($outOfRange->isNotEmpty()) {
            $warnings[] = "{$outOfRange->count()} entries fall outside weeks 1–".config('practicum.weeks').' and were left out.';
        }

        return $warnings;
    }

    public function exportTemplate(): string
    {
        return resource_path('templates/practicum-log-book.xlsx');
    }

    public function registerEvents(): array
    {
        return [
            BeforeWriting::class => fn (BeforeWriting $event) => $this->fill($event->writer->getDelegate()),
        ];
    }

    private function fill(Spreadsheet $spreadsheet): void
    {
        $this->fillCover($spreadsheet->getSheetByNameOrThrow('COVER'));
        $this->fillClientTracker($spreadsheet->getSheetByNameOrThrow('CLIENT TRACKER'));

        $byWeek = $this->entries()->groupBy('week');

        foreach (range(1, config('practicum.weeks')) as $week) {
            $extraRows = $this->fillWeek(
                $spreadsheet->getSheetByNameOrThrow(sprintf('W%02d', $week)),
                $week,
                $byWeek->get($week, collect()),
            );

            $this->shiftSummaryReferences($spreadsheet->getSheetByNameOrThrow('SUMMARY'), sprintf('W%02d', $week), $extraRows);
        }
    }

    /**
     * PhpSpreadsheet only moves formulas on the sheet that grew, so point the
     * SUMMARY's references to a week's totals at the rows they were pushed down to.
     */
    private function shiftSummaryReferences(Worksheet $summary, string $weekSheet, int $extraRows): void
    {
        if ($extraRows === 0) {
            return;
        }

        foreach ($summary->getCellCollection()->getCoordinates() as $coordinate) {
            $cell = $summary->getCell($coordinate);

            if (! $cell->isFormula()) {
                continue;
            }

            $cell->setValue(preg_replace_callback(
                '/\''.$weekSheet.'\'!(\$?[A-Z]+\$?)(\d+)/',
                fn (array $match): string => "'{$weekSheet}'!{$match[1]}".($match[2] >= self::LAST_ENTRY_ROW ? $match[2] + $extraRows : $match[2]),
                $cell->getValue(),
            ));
        }
    }

    private function fillCover(Worksheet $sheet): void
    {
        $student = config('practicum.student');

        foreach ([
            'C7' => 'name',
            'C9' => 'matriculation_no',
            'C11' => 'semester',
            'C13' => 'site_supervisor',
            'C15' => 'academic_supervisor',
            'C17' => 'organization',
            'C19' => 'site_address',
        ] as $cell => $key) {
            $sheet->setCellValue($cell, $student[$key]);
        }
    }

    /**
     * One row per client with individual sessions, first sessions first. The
     * template has 10 client rows x 4 session columns; extra rows and session
     * columns are inserted inside those blocks so styling carries over.
     */
    private function fillClientTracker(Worksheet $sheet): void
    {
        $sessionsByClient = IndividualCounsellingLog::query()
            ->whereNotNull('session_date')
            ->orderBy('session_date')
            ->get()
            ->groupBy('client_id')
            ->values();

        $clients = Client::with(['intake', 'intakeV2'])->findMany($sessionsByClient->map->first()->pluck('client_id'))->keyBy('id');

        $clientSlots = max($sessionsByClient->count(), self::TRACKER_CLIENT_SLOTS);
        $sessionSlots = max($sessionsByClient->max->count() ?? 0, self::TRACKER_SESSION_SLOTS);
        $lastTemplateRow = self::TRACKER_FIRST_ROW + self::TRACKER_CLIENT_SLOTS - 1;
        $firstSessionColumn = Coordinate::columnIndexFromString('E');
        $lastSessionColumn = Coordinate::stringFromColumnIndex($firstSessionColumn + $sessionSlots - 1);

        if ($clientSlots > self::TRACKER_CLIENT_SLOTS) {
            $sheet->insertNewRowBefore($lastTemplateRow, $clientSlots - self::TRACKER_CLIENT_SLOTS);
        }

        if ($sessionSlots > self::TRACKER_SESSION_SLOTS) {
            $sheet->insertNewColumnBefore('I', $sessionSlots - self::TRACKER_SESSION_SLOTS);
            $width = $sheet->getColumnDimension('H')->getWidth();

            foreach (range(self::TRACKER_SESSION_SLOTS, $sessionSlots - 1) as $sessionSlot) {
                $column = Coordinate::stringFromColumnIndex($firstSessionColumn + $sessionSlot);
                $sheet->setCellValue("{$column}4", 'Session '.($sessionSlot + 1)."\nDate");
                $sheet->getColumnDimension($column)->setWidth($width);
            }
        }

        $totalColumn = Coordinate::stringFromColumnIndex($firstSessionColumn + $sessionSlots);

        for ($slot = 0; $slot < $clientSlots; $slot++) {
            $row = self::TRACKER_FIRST_ROW + $slot;
            $sessions = $sessionsByClient->get($slot);
            $client = $sessions ? $clients->get($sessions->first()->client_id) : null;

            $sheet->setCellValue("A{$row}", $slot + 1);
            $sheet->setCellValue("B{$row}", $client?->client_code);
            $sheet->setCellValue("C{$row}", $client?->age);
            $sheet->setCellValue("D{$row}", $client?->gender);

            for ($sessionSlot = 0; $sessionSlot < $sessionSlots; $sessionSlot++) {
                $sessionDate = $sessions?->get($sessionSlot)?->session_date;

                $sheet->setCellValue(
                    Coordinate::stringFromColumnIndex($firstSessionColumn + $sessionSlot).$row,
                    $sessionDate ? Date::PHPToExcel($sessionDate) : null,
                );
            }

            $sheet->setCellValue("{$totalColumn}{$row}", "=COUNTA(E{$row}:{$lastSessionColumn}{$row})");
        }
    }

    /**
     * The template has 15 entry rows; busier weeks get extra rows inserted inside
     * that block, so the weekly totals stretch to cover them.
     *
     * @param  Collection<int, LogBookEntry>  $entries
     * @return int the number of rows inserted
     */
    private function fillWeek(Worksheet $sheet, int $week, Collection $entries): int
    {
        $from = LogBookEntry::weekStart($week);

        $sheet->setCellValue('G2', Date::PHPToExcel($from));
        $sheet->setCellValue('J2', Date::PHPToExcel($from->copy()->addDays(6)));

        $rows = $entries->values();
        $extraRows = max($rows->count() - (self::LAST_ENTRY_ROW - self::FIRST_ENTRY_ROW + 1), 0);

        if ($extraRows > 0) {
            $sheet->insertNewRowBefore(self::LAST_ENTRY_ROW, $extraRows);
        }

        for ($row = self::FIRST_ENTRY_ROW; $row <= self::LAST_ENTRY_ROW + $extraRows; $row++) {
            $entry = $rows->get($row - self::FIRST_ENTRY_ROW);

            $sheet->setCellValue("A{$row}", $row - self::FIRST_ENTRY_ROW + 1);
            $sheet->setCellValue("B{$row}", $entry ? Date::PHPToExcel($entry->session_date) : null);
            $sheet->setCellValue("C{$row}", $entry?->timeRange());
            $sheet->setCellValue("D{$row}", $entry?->location);
            $sheet->setCellValue("E{$row}", $entry?->description);
            $sheet->setCellValue("F{$row}", $entry?->activity->getLabel());
            $sheet->setCellValue("G{$row}", $entry?->client_code);
            $sheet->setCellValue("H{$row}", $entry?->number_of_clients);
            $sheet->setCellValue("I{$row}", $entry ? (float) $entry->duration_hours : null);
            $sheet->setCellValue("J{$row}", $entry?->notes);
        }

        return $extraRows;
    }

    /**
     * @return Collection<int, LogBookEntry>
     */
    private function entries(): Collection
    {
        return $this->entries ??= LogBookEntry::query()
            ->orderBy('session_date')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get();
    }
}
