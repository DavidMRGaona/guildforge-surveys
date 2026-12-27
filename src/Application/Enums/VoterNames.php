<?php

declare(strict_types=1);

namespace Modules\Surveys\Application\Enums;

/**
 * Which name of an account a result carries. Asked every time, so nobody hands out the account name, often the
 * person's full name, without choosing it (surveys#207).
 */
enum VoterNames
{
    /** The public name, for everybody on the website: whoever answers and whoever organizes (surveys#210) */
    case PublicName;

    /** The account name, only for the team, in the panel */
    case AccountName;
}
