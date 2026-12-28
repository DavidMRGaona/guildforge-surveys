<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Export;

use App\Application\Spreadsheets\FormulaGuard;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Excel through openspout, which the core already installs with Filament's exports.
 */
final class XlsxSurveyExport
{
    /** What XML cannot hold, however it is escaped */
    private const string NOT_IN_XML = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u';

    public function writeToFile(ExportTable $table, string $path): void
    {
        $options = new Options;
        // The ones left out would go with the name of openspout, which escapes the title itself
        $options->setProperties(new Properties(title: $this->oneLine($table->title), application: null, creator: null, lastModifiedBy: null));
        $writer = new Writer($options);
        $writer->openToFile($path);
        // openspout writes a text starting with "=" as a formula: guard values as the CSV does
        $writer->addRow(Row::fromValues(array_map(FormulaGuard::neutralise(...), $table->headers)));

        foreach ($table->rows as $row) {
            $writer->addRow(Row::fromValues(array_map($this->guarded(...), $row)));
        }

        $writer->close();
    }

    private function oneLine(string $text): string
    {
        return Str::squish((string) preg_replace(self::NOT_IN_XML, '', mb_scrub($text)));
    }

    private function guarded(string|int|null $value): string|int|null
    {
        return is_string($value) ? FormulaGuard::neutralise($value) : $value;
    }
}
