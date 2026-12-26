<?php

declare(strict_types=1);

namespace Modules\Surveys\Application\Enums;

/**
 * Which name of an account a result carries. Asked every time, so nobody hands out the account name, often the
 * person's full name, without choosing it (surveys#207).
 */
enum VoterNames
{
    /** The public name, for the other people a survey is sent to */
    case PublicName;

    /** The account name, only for whoever organizes or manages the survey */
    case AccountName;
}
