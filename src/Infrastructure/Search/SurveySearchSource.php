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
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\AnswerableSurveys;

/**
 * The open general surveys sent to accounts, found only by whoever may answer them. Only the
 * audiences the search itself knows are indexed: every account (stored for signed-in visitors)
 * and association members (stored for members). A survey of some roles or of a subject is never
 * indexed: the search counts its matches before the results of a page are checked, so a stored
 * document would tell others such a survey exists and which words it holds.
 *
 * Every result is then checked again with the person searching, by the rule of the answering page
 * (AnswerableSurveys): the audience is fixed when the survey opens, and each account answers it
 * once. Surveys answered only through a guest's link or the public link are never indexed, and
 * the link itself never reaches the index.
 *
 * Accepted remainder: the stored audience is the class the survey went to, a little wider than the
 * accounts fixed when it opened. An account created after it opened, one deactivated then and
 * restored later, or someone who became a member after a members' survey opened never gets the row,
 * but its count still shows where the rows of the page are not checked (another tab, or every tab
 * with more matches than rows). That tells the title and description of a survey sent to a class
 * the account already belongs to, and nothing to anybody outside it; the core has no audience per
 * person to store instead.
 *
 * Only the title and the description: never the questions, the options or any answer.
 */
final readonly class SurveySearchSource implements ChecksSearchHits, IndexedSearchSourceInterface
{
    public const string TYPE = 'surveys.surveys';

    /**
     * The audiences a survey is searchable with, and the search audience each is stored for.
     */
    private const array AUDIENCES = [
        AudienceType::AllUsers->value => SearchAudience::Authenticated,
        AudienceType::AssociationMembers->value => SearchAudience::Members,
    ];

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
            ->whereIn('audience_type', array_keys(self::AUDIENCES))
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
        return $this->answerable->sentToAccounts(now()->toDateTimeImmutable())
            ->whereIn('audience_type', array_keys(self::AUDIENCES));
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
            // listed() reads only these audiences; anything else would fall back to the narrowest one
            audience: self::AUDIENCES[$survey->audience_type] ?? SearchAudience::Members,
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
