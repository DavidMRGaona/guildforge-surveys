<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Search;

use App\Application\Search\Services\SearchIndexerInterface;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;

/**
 * Keeps a survey's search document in line with its row: every save refreshes it (opening,
 * closing, waiting for review, a new title or description; the source drops it once the survey
 * takes no responses) and deleting forgets it. Who it was sent to is fixed in the same transaction
 * that opens it, and the indexer runs after the commit and never throws.
 */
final readonly class RefreshesSurveySearchDocuments
{
    public function __construct(private SearchIndexerInterface $indexer) {}

    public function saved(SurveyModel $survey): void
    {
        $this->indexer->refresh(SurveySearchSource::TYPE, (string) $survey->getKey());
    }

    public function deleted(SurveyModel $survey): void
    {
        $this->indexer->forget(SurveySearchSource::TYPE, (string) $survey->getKey());
    }
}
