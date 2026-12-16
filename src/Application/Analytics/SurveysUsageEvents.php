<?php

declare(strict_types=1);

namespace Modules\Surveys\Application\Analytics;

use App\Application\Analytics\DTOs\UsageEventDefinitionDTO;
use App\Application\Analytics\DTOs\UsagePropertyDTO;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\ValueObjects\SubjectSnapshot;

/**
 * What the module tells the site's usage analytics (core#943). Only closed choices, counts in
 * buckets and nothing else: never an answer, a title, a name or the id of a survey, a subject or
 * an account. Surveys have no public listing, so there are no filters.
 */
final class SurveysUsageEvents
{
    public const string RESPONSE_SUBMITTED = 'surveys.response.submitted';

    public const string RESULTS_VIEWED = 'surveys.results.viewed';

    public const string SURVEY_OPENED = 'surveys.survey.opened';

    public const string VIEWER_ORGANIZER = 'organizer';

    public const string VIEWER_RESPONDENT = 'respondent';

    /** A survey with no subject. */
    public const string SUBJECT_GENERAL = 'general';

    public const string SUBJECT_OTHER = 'other';

    /** The subject types worth telling apart; any other module's maps to `other`. */
    private const array SUBJECT_TYPES = ['game-table', 'campaign', 'campaign-session', 'event'];

    /**
     * @return list<UsageEventDefinitionDTO>
     */
    public static function definitions(): array
    {
        $subject = UsagePropertyDTO::choice([self::SUBJECT_GENERAL, ...self::SUBJECT_TYPES, self::SUBJECT_OTHER]);

        return [
            new UsageEventDefinitionDTO(self::RESPONSE_SUBMITTED, 'Respuesta enviada', [
                'subject_type' => $subject,
                'questions_bucket' => UsagePropertyDTO::bucket(),
            ]),
            new UsageEventDefinitionDTO(self::RESULTS_VIEWED, 'Resultados abiertos', [
                'viewer' => UsagePropertyDTO::choice([self::VIEWER_ORGANIZER, self::VIEWER_RESPONDENT]),
                'subject_type' => $subject,
            ]),
            new UsageEventDefinitionDTO(self::SURVEY_OPENED, 'Encuesta publicada', [
                'subject_type' => $subject,
                'kind' => UsagePropertyDTO::choice(SurveyKind::class),
            ]),
        ];
    }

    public static function subjectType(?SubjectSnapshot $subject): string
    {
        if (! $subject instanceof SubjectSnapshot) {
            return self::SUBJECT_GENERAL;
        }

        return in_array($subject->sourceType, self::SUBJECT_TYPES, true) ? $subject->sourceType : self::SUBJECT_OTHER;
    }
}
