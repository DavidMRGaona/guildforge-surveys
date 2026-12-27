<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Support;

use App\Application\Surveys\DTOs\SurveySubjectDTO;
use Modules\Surveys\Application\Factories\SubjectSnapshotFactory;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;

/**
 * Stored surveys about the example source's thing-1, for the panel tests.
 */
trait BuildsEndSurveys
{
    /**
     * The thing's end survey, waiting for its end.
     */
    private function endSurvey(bool $sendOnEnd = false, int $delay = 0): Survey
    {
        return $this->storeSurvey(true, $sendOnEnd, $delay);
    }

    /**
     * A draft about the thing that has nothing to do with its end.
     */
    private function ownSurvey(): Survey
    {
        return $this->storeSurvey(false, false, 0);
    }

    private function storeSurvey(bool $forTheEnd, bool $sendOnEnd, int $delay): Survey
    {
        $thing = (new ExampleThingSource)->find('thing-1');
        assert($thing instanceof SurveySubjectDTO);

        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: 'Valoración de ejemplo',
            description: null,
            definition: SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: AudienceType::Subject,
            subject: SubjectSnapshotFactory::fromDto($thing),
            durationDays: 7,
            subjectEndKey: $forTheEnd ? ExampleThingSource::TYPE.':thing-1' : null,
            sendOnEnd: $sendOnEnd,
            sendDelayHours: $delay,
        );
        $this->app->make(SurveyRepositoryInterface::class)->save($survey);

        return $survey;
    }

    private function modelOf(Survey $survey): SurveyModel
    {
        return SurveyModel::query()->findOrFail($survey->id()->value);
    }

    private function storedOf(Survey $survey): Survey
    {
        return $this->app->make(SurveyRepositoryInterface::class)->findOrFail($survey->id());
    }
}
