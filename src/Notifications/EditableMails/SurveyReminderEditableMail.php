<?php

declare(strict_types=1);

namespace Modules\Surveys\Notifications\EditableMails;

/**
 * The reminder sent before a survey closes to whoever has not answered, editable from the panel (surveys#174).
 */
final readonly class SurveyReminderEditableMail extends AbstractSurveyInvitationEditableMail
{
    public const string KEY = 'surveys.reminder';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('surveys::emails.editable.reminder.label');
    }

    public function description(): string
    {
        return __('surveys::emails.editable.reminder.description');
    }

    protected function isReminder(): bool
    {
        return true;
    }
}
