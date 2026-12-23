<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\AnnouncedContent;

use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use Illuminate\Support\Str;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\SurveyId;

/**
 * Whether an announced general survey can still be announced (core#1169): while it takes responses.
 * One closed, past its closing date, back in review or deleted would only lead to a page that
 * refuses to answer. A failing query is left to throw, so the announcement is tried again.
 */
final readonly class SurveyAnnouncedContentSource implements AnnouncedContentSourceInterface
{
    public const string TYPE = 'surveys.survey';

    public function __construct(private SurveyRepositoryInterface $surveys) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function isAnnounceable(string $id): bool
    {
        // PostgreSQL refuses anything else in the query
        $survey = Str::isUuid($id) ? $this->surveys->find(new SurveyId($id)) : null;

        return $survey instanceof Survey
            && $survey->isAnnouncedInChannels()
            && $survey->isAcceptingResponses(now()->toDateTimeImmutable());
    }
}
