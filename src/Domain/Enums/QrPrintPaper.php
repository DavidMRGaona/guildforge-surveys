<?php

declare(strict_types=1);

namespace Modules\Surveys\Domain\Enums;

/**
 * How a survey's QR code is printed (surveys#178). Both are A4 sheets: almost no home printer
 * takes A6 paper, so the A6 option puts four copies on an A4 to cut.
 */
enum QrPrintPaper: string
{
    case A4 = 'a4';
    case A6 = 'a6';

    /** Copies on the printed sheet. */
    public function copies(): int
    {
        return match ($this) {
            self::A4 => 1,
            self::A6 => 4,
        };
    }

    /** Side of each printed code in centimetres. */
    public function codeSideCm(): float
    {
        return match ($this) {
            self::A4 => 14.0,
            self::A6 => 6.5,
        };
    }

    public function label(): string
    {
        return strtoupper($this->value);
    }
}
