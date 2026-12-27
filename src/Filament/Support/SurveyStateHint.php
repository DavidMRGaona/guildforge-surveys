<?php

declare(strict_types=1);

namespace Modules\Surveys\Filament\Support;

use App\Application\Services\TimezoneServiceInterface;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;

/**
 * What is going on with a draft beyond being one, as the web tells its organizers: when it goes
 * out, that it will not, or why it was rejected (surveys#214).
 */
final class SurveyStateHint
{
    public static function for(SurveyModel $survey): ?string
    {
        if ($survey->status !== SurveyStatus::Draft->value) {
            return null;
        }

        // Dismissed first: nothing else about it holds any more, whatever it was waiting for
        return match (true) {
            self::isDismissed($survey) => self::text('state_dismissed'),
            self::isAwaitingEnd($survey) => self::awaitingEnd($survey),
            is_string($survey->rejection_reason) => self::text('state_rejected', ['reason' => $survey->rejection_reason]),
            $survey->scheduled_send_at !== null => self::text('state_scheduled', ['date' => app(TimezoneServiceInterface::class)->format($survey->scheduled_send_at)]),
            $survey->subject_end_key !== null && $survey->opens_at === null => self::text('state_to_send'),
            default => null,
        };
    }

    /**
     * Not to be sent, by whoever organizes it or because its subject was cancelled.
     */
    public static function isDismissed(SurveyModel $survey): bool
    {
        return $survey->dismissed_at !== null && $survey->opens_at === null;
    }

    /**
     * Prepared for its subject's end, which has not come: as Survey::isAwaitingSubjectEnd(), and
     * not dismissed.
     */
    public static function isAwaitingEnd(SurveyModel $survey): bool
    {
        return $survey->subject_end_key !== null
            && $survey->subject_ended_at === null
            && $survey->opens_at === null
            && $survey->dismissed_at === null;
    }

    private static function awaitingEnd(SurveyModel $survey): string
    {
        return match (true) {
            ! $survey->send_on_end => self::text('awaiting_end_one_click'),
            $survey->send_delay_hours === 0 => self::text('awaiting_end_auto_now'),
            default => self::text('awaiting_end_auto', ['hours' => $survey->send_delay_hours]),
        };
    }

    /**
     * @param  array<string, int|string>  $replace
     */
    private static function text(string $key, array $replace = []): string
    {
        return (string) __("surveys::filament.survey.{$key}", $replace);
    }
}
