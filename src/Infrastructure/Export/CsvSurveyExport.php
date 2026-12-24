<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Export;

use App\Application\Spreadsheets\FormulaGuard;

/**
 * CSV for spreadsheets: UTF-8 with BOM, so accents read right, and `;` as separator, which
 * Excel expects with Spanish regional settings. Answers are written by anyone the survey reaches:
 * no spreadsheet may run one as a formula, whatever separator it splits the file by.
 */
final class CsvSurveyExport
{
    /**
     * @param  resource  $output
     */
    public function write(ExportTable $table, $output): void
    {
        fwrite($output, "\u{FEFF}");
        fputcsv($output, array_map(FormulaGuard::neutraliseInCsv(...), $table->headers), separator: ';', escape: '');

        foreach ($table->rows as $row) {
            fputcsv($output, array_map($this->guarded(...), $row), separator: ';', escape: '');
        }
    }

    private function guarded(string|int|null $value): string|int|null
    {
        return is_string($value) ? FormulaGuard::neutraliseInCsv($value) : $value;
    }
}
