<?php

declare(strict_types=1);

namespace Modules\Surveys\Notifications\EditableMails;

/**
 * The invitation sent when a survey opens, editable from the panel (surveys#174).
 */
final readonly class SurveyInvitationEditableMail extends AbstractSurveyInvitationEditableMail
{
    public const string KEY = 'surveys.invitation';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('surveys::emails.editable.invitation.label');
    }

    public function description(): string
    {
        return __('surveys::emails.editable.invitation.description');
    }

    protected function isReminder(): bool
    {
        return false;
    }
}
