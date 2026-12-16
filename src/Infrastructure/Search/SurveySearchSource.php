<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Search;

use App\Application\Search\Contracts\ChecksSearchHits;
use App\Application\Search\Contracts\IndexedSearchSourceInterface;
use App\Application\Search\DTOs\SearchDocumentDTO;
use App\Domain\Search\Enums\SearchAudience;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\AnswerableSurveys;

/**
 * The open surveys sent to accounts, found only by whoever may answer them. Each survey has its
 * own audience (everybody, members, some roles, the people of a subject), fixed when it opens, so
 * the stored document only says «signed in» and every result is checked again with the person
 * searching, by the rule of the answering page (AnswerableSurveys). Surveys answered only through
 * a guest's link or the public link are never indexed, and the link itself never reaches the index.
 *
 * Only the title and the description: never the questions, the options or any answer.
 */
final readonly class SurveySearchSource implements ChecksSearchHits, IndexedSearchSourceInterface
{
    public const string TYPE = 'surveys.surveys';

    public function __construct(private AnswerableSurveys $answerable) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return __('surveys::messages.search.label');
    }

    public function itemLabel(): string
    {
        return __('surveys::messages.search.item');
    }

    /**
     * A survey that ended is never shown, so results have no past tag.
     */
    public function pastLabel(): ?string
    {
        return null;
    }

    public function document(string $id): ?SearchDocumentDTO
    {
        // Keys are uuids: anything else matches no row, and PostgreSQL rejects it in the query
        if (! Str::isUuid($id)) {
            return null;
        }

        $survey = $this->listed()->whereKey($id)->first();

        return $survey instanceof SurveyModel ? $this->toDocument($survey) : null;
    }

    /**
     * @return iterable<SearchDocumentDTO>
     */
    public function documents(): iterable
    {
        foreach ($this->listed()->lazyById(200) as $survey) {
            yield $this->toDocument($survey);
        }
    }

    /**
     * Fails closed: a guest, or anything that is not an account, finds none.
     */
    public function visibleSearchHits(array $ids, ?object $user): array
    {
        if (! $user instanceof Authenticatable) {
            return [];
        }

        $uuids = array_values(array_filter($ids, Str::isUuid(...)));
        if ($uuids === []) {
            return [];
        }

        $visible = $this->answerable->pendingFor((string) $user->getAuthIdentifier(), now()->toDateTimeImmutable())
            ->whereKey($uuids)
            ->pluck('id')
            ->all();

        return array_values(array_map(strval(...), $visible));
    }

    /**
     * @return Builder<SurveyModel>
     */
    private function listed(): Builder
    {
        return $this->answerable->sentToAccounts(now()->toDateTimeImmutable());
    }

    private function toDocument(SurveyModel $survey): SearchDocumentDTO
    {
        return new SearchDocumentDTO(
            id: $survey->id,
            title: $survey->title,
            body: $this->plain($survey->description),
            url: route('surveys.respond', $survey->id, false),
            // A survey is over at its closing date (the search then shows it as past), and the
            // checked results leave it out from that moment anyway
            endsAt: $survey->closes_at?->toDateTimeImmutable(),
            publishedAt: $survey->opens_at?->toDateTimeImmutable(),
            audience: SearchAudience::Authenticated,
        );
    }

    /**
     * The description is plain text, shown as text: only its spacing is folded into one line.
     */
    private function plain(?string $text): string
    {
        if ($text === null) {
            return '';
        }

        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? $text);
    }
}
