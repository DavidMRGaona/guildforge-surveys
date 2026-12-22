<?php

declare(strict_types=1);

namespace Modules\Surveys\Domain\Services;

/**
 * An activity without a name for somebody gives their address instead. A name is kept in plain text
 * and after the survey closes, and an address is not: such a name is no name.
 */
final class GuestName
{
    public static function orNull(string $name): ?string
    {
        return self::isAddress($name) ? null : $name;
    }

    public static function isAddress(string $name): bool
    {
        return preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', trim($name)) === 1;
    }
}
