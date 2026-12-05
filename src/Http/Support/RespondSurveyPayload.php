<?php

declare(strict_types=1);

namespace Modules\Surveys\Http\Support;

use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\ValueObjects\SubjectSnapshot;

/**
 * The top of the answering page, for a response or its preview: the survey and, when it is
 * about something, what it is about as it was when it opened.
 */
final readonly class RespondSurveyPayload
{
    public function __construct(private SurveySubjectSourceRegistryInterface $sources) {}

    /**
     * @return array{id: string, kind: string, title: string, description: ?string, anonymous: bool, closesAt: ?string}
     */
    public function survey(Survey $survey): array
    {
        return [
            'id' => $survey->id()->value,
            'kind' => $survey->kind()->value,
            'title' => $survey->title(),
            'description' => $survey->description(),
            'anonymous' => $survey->isAnonymous(),
            'closesAt' => $survey->closesAt()?->format(DATE_ATOM),
        ];
    }

    /**
     * The kind of subject is named by its source, or left out once the module that offered it
     * is gone.
     *
     * @return array{typeLabel: ?string, title: string, startsAt: ?string, url: ?string}
     */
    public function subject(SubjectSnapshot $subject): array
    {
        return [
            'typeLabel' => $this->sources->source($subject->sourceType)?->sourceLabel(),
            'title' => $subject->title,
            'startsAt' => $subject->startsAt?->format(DATE_ATOM),
            'url' => $subject->url,
        ];
    }
}
