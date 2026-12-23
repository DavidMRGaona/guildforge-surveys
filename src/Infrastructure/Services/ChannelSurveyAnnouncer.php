<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Services;

use App\Domain\Surveys\Events\GeneralSurveyOpened;
use Illuminate\Support\Facades\DB;
use Modules\Surveys\Application\Contracts\SurveyAnnouncerInterface;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Infrastructure\AnnouncedContent\SurveyAnnouncedContentSource;
use Throwable;

/**
 * Dispatches the core's GeneralSurveyOpened event, which a channel module listens to. The link
 * is the public one when the survey has it; otherwise the page that asks to sign in. The type in
 * the event says who tells, when the message goes out, whether the survey can still be announced
 * (core#1169). A failure to announce is reported and never breaks the opening.
 */
final readonly class ChannelSurveyAnnouncer implements SurveyAnnouncerInterface
{
    /** Where the survey is answered now: a public link that is renewed changes it */
    public static function urlOf(Survey $survey): string
    {
        $id = $survey->id()->value;
        $token = $survey->publicToken();

        return $token === null ? route('surveys.respond', $id) : route('surveys.public', [$id, $token]);
    }

    public function announceOpened(Survey $survey): void
    {
        $event = new GeneralSurveyOpened(
            surveyId: $survey->id()->value,
            title: $survey->title(),
            description: $survey->description(),
            isPoll: $survey->kind() === SurveyKind::Poll,
            closesAt: $survey->closesAt(),
            url: self::urlOf($survey),
            sourceType: SurveyAnnouncedContentSource::TYPE,
        );

        // The survey is already open: a listener that fails is logged, never undoes the opening
        DB::afterCommit(static function () use ($event): void {
            try {
                event($event);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }
}
