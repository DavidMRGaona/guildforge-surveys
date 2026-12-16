<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Infrastructure\Search;

use App\Application\Search\Services\SearchSourceRegistryInterface;
use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\DTOs\SurveyGuestDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\Search\Enums\SearchAudience;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Search\Persistence\Eloquent\Models\SearchDocumentModel;
use DateTimeImmutable;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Search\SurveySearchSource;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Surveys in the site search: the open ones, found only by whoever may answer them with their
 * account. The test queue is "sync", so the after-commit refresh runs inside the test.
 */
final class SurveySearchSourceTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private SurveySearchSource $source;

    private SurveyLifecycleService $lifecycle;

    private SurveyRepositoryInterface $surveys;

    private UserModel $player;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        ExampleThingSource::reset();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
        $this->source = $this->app->make(SurveySearchSource::class);
        $this->lifecycle = $this->app->make(SurveyLifecycleService::class);
        $this->surveys = $this->app->make(SurveyRepositoryInterface::class);
        $this->player = UserModel::factory()->create();
    }

    public function test_the_registry_offers_surveys_with_their_labels(): void
    {
        $sources = array_values(array_filter(
            $this->app->make(SearchSourceRegistryInterface::class)->indexedSources(),
            static fn ($source): bool => $source->type() === 'surveys.surveys',
        ));

        $this->assertCount(1, $sources);
        $this->assertInstanceOf(SurveySearchSource::class, $sources[0]);
        $this->assertSame('Encuestas', $this->source->label());
        $this->assertSame('Encuesta', $this->source->itemLabel());
        $this->assertNull($this->source->pastLabel());
    }

    public function test_an_open_survey_has_its_title_and_description_and_never_its_questions(): void
    {
        $id = $this->openSubjectSurvey('Valora la partida', [$this->player->id], description: "Cuéntanos qué tal\n\n  fue la tarde ");

        $document = $this->source->document($id->value);

        $this->assertNotNull($document);
        $this->assertSame($id->value, $document->id);
        $this->assertSame('Valora la partida', $document->title);
        $this->assertSame('Cuéntanos qué tal fue la tarde', $document->body);
        $this->assertSame(route('surveys.respond', $id->value, false), $document->url);
        $this->assertSame(SearchAudience::Authenticated, $document->audience);
        $this->assertNull($document->meta);
        $this->assertNull($document->keywords);
        $this->assertStringNotContainsString('¿Qué tal?', $document->title.$document->body);
        $this->assertStringNotContainsString('Muy bien', $document->title.$document->body);
    }

    public function test_the_closing_date_ends_it_and_the_opening_date_publishes_it(): void
    {
        $id = $this->openSubjectSurvey('Con fecha', [$this->player->id]);
        $survey = $this->surveys->findOrFail($id);

        $document = $this->source->document($id->value);

        $this->assertNotNull($document);
        $this->assertNull($document->startsAt);
        $this->assertEquals($survey->closesAt(), $document->endsAt);
        $this->assertEquals($survey->opensAt(), $document->publishedAt);
        $this->assertFalse($document->finished);
    }

    public function test_surveys_that_do_not_take_responses_have_no_document(): void
    {
        $draft = $this->generalSurvey('Borrador');
        $closed = $this->openSubjectSurvey('Cerrada', [$this->player->id]);
        $this->lifecycle->close($closed);
        $pending = $this->openSubjectSurvey('En revisión', [$this->player->id]);
        $this->changeStatus($pending, SurveyStatus::PendingReview);
        $late = $this->openSubjectSurvey('Fuera de plazo', [$this->player->id]);
        $this->travelTo(now()->addDays(8));

        foreach ([$draft, $closed, $pending, $late] as $id) {
            $this->assertNull($this->source->document($id->value));
        }
        $this->assertSame([], $this->listedIds());
    }

    public function test_a_survey_answered_only_through_links_has_no_document(): void
    {
        $guests = $this->openSubjectSurvey('Solo invitaciones', [], guests: [new SurveyGuestDTO('guest-1', 'Invitada', 'invitada@example.com')]);
        $public = $this->openGeneralSurvey('Solo enlace', AudienceType::Roles, roles: ['nobody_has_this_role'], publicLink: true);

        $this->assertNull($this->source->document($guests->value));
        $this->assertNull($this->source->document($public->value));
        $this->assertSame([], $this->listedIds());
    }

    public function test_every_open_survey_sent_to_accounts_is_listed(): void
    {
        $subject = $this->openSubjectSurvey('De una ficha', [$this->player->id]);
        $general = $this->openGeneralSurvey('Para todos', AudienceType::AllUsers);
        $this->generalSurvey('Borrador');

        $this->assertEqualsCanonicalizing([$subject->value, $general->value], $this->listedIds());
    }

    public function test_ids_that_are_not_uuids_or_unknown_have_no_document(): void
    {
        $this->assertNull($this->source->document('not-a-uuid'));
        $this->assertNull($this->source->document(SurveyId::generate()->value));
    }

    public function test_opening_a_survey_stores_its_document(): void
    {
        $id = $this->openSubjectSurvey('Recién abierta', [$this->player->id]);

        $this->assertSame([$id->value], $this->storedIds());
        $this->assertSame('Recién abierta', SearchDocumentModel::query()->where('type', 'surveys.surveys')->value('title'));
    }

    public function test_closing_a_survey_forgets_its_document(): void
    {
        $id = $this->openSubjectSurvey('Se cierra', [$this->player->id]);

        $this->lifecycle->close($id);

        $this->assertSame([], $this->storedIds());
    }

    public function test_a_survey_waiting_for_review_leaves_the_index_and_comes_back_when_open_again(): void
    {
        $id = $this->openSubjectSurvey('En revisión', [$this->player->id]);

        $this->changeStatus($id, SurveyStatus::PendingReview);
        $this->assertSame([], $this->storedIds());

        $this->changeStatus($id, SurveyStatus::Open);
        $this->assertSame([$id->value], $this->storedIds());
    }

    public function test_editing_the_title_rewrites_its_document(): void
    {
        $id = $this->openSubjectSurvey('Título viejo', [$this->player->id]);
        $survey = $this->surveys->findOrFail($id);

        $survey->editDetails('Título nuevo', 'Otra descripción', hasResponses: false);
        $this->surveys->save($survey);

        $stored = SearchDocumentModel::query()->where('type', 'surveys.surveys')->where('source_id', $id->value)->firstOrFail();
        $this->assertSame('Título nuevo', $stored->title);
        $this->assertSame('Otra descripción', $stored->body);
    }

    public function test_deleting_a_survey_forgets_its_document(): void
    {
        $id = $this->openSubjectSurvey('Se borra', [$this->player->id]);

        $this->surveys->delete($id);

        $this->assertSame([], $this->storedIds());
    }

    public function test_only_whoever_may_answer_finds_it(): void
    {
        $mine = $this->openSubjectSurvey('Mía', [$this->player->id]);
        $others = $this->openSubjectSurvey('Ajena', [UserModel::factory()->create()->id]);
        $general = $this->openGeneralSurvey('Para todos', AudienceType::AllUsers);
        $latecomer = UserModel::factory()->create();

        $ids = [$mine->value, $others->value, $general->value];

        $this->assertEqualsCanonicalizing([$mine->value, $general->value], $this->source->visibleSearchHits($ids, $this->player));
        // The audience is fixed when the survey opens: an account created later is not part of it
        $this->assertSame([], $this->source->visibleSearchHits($ids, $latecomer));
        $this->assertSame([], $this->source->visibleSearchHits($ids, null));
    }

    public function test_surveys_that_stopped_taking_responses_are_taken_away(): void
    {
        $closed = $this->openSubjectSurvey('Cerrada', [$this->player->id]);
        $pending = $this->openSubjectSurvey('En revisión', [$this->player->id]);
        $open = $this->openSubjectSurvey('Abierta', [$this->player->id], closesAt: now()->addDays(30)->toDateTimeImmutable());
        $late = $this->openSubjectSurvey('Fuera de plazo', [$this->player->id]);
        // Changed behind the index's back, as a stale document would find them
        SurveyModel::query()->whereKey($closed->value)->update(['status' => SurveyStatus::Closed->value]);
        SurveyModel::query()->whereKey($pending->value)->update(['status' => SurveyStatus::PendingReview->value]);
        $this->travelTo(now()->addDays(8));

        $hits = $this->source->visibleSearchHits([$closed->value, $pending->value, $open->value, $late->value], $this->player);

        $this->assertSame([$open->value], $hits);
    }

    public function test_a_survey_already_answered_is_no_longer_found_by_whoever_answered_it(): void
    {
        $other = UserModel::factory()->create();
        $id = $this->openSubjectSurvey('Respondida', [$this->player->id, $other->id]);

        $this->app->make(SubmissionService::class)->submit($id, Respondent::account($this->player->id), ['q-1' => 'o-1']);

        $this->assertSame([], $this->source->visibleSearchHits([$id->value], $this->player));
        // The document stays for whoever still has to answer it
        $this->assertSame([$id->value], $this->source->visibleSearchHits([$id->value], $other));
        $this->assertSame([$id->value], $this->storedIds());
    }

    public function test_the_site_search_shows_it_only_to_whoever_may_answer(): void
    {
        $this->openSubjectSurvey('Valoración de dragones', [$this->player->id]);
        $query = route('search.suggestions', ['q' => 'dragones']);

        $this->actingAs($this->player)->getJson($query)
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.type', 'surveys.surveys')
            ->assertJsonPath('results.0.typeLabel', 'Encuesta')
            ->assertJsonPath('results.0.title', 'Valoración de dragones')
            ->assertJsonPath('total', 1);

        $this->actingAs(UserModel::factory()->create())->getJson($query)
            ->assertOk()
            ->assertExactJson(['results' => [], 'total' => 0]);

        auth()->logout();
        $this->getJson($query)->assertOk()->assertExactJson(['results' => [], 'total' => 0]);
    }

    public function test_it_finds_the_surveys_the_answering_page_opens_and_no_other(): void
    {
        $other = UserModel::factory()->create();
        $ids = [
            $this->openSubjectSurvey('Mía', [$this->player->id]),
            $this->openSubjectSurvey('De las dos', [$this->player->id, $other->id]),
            $this->openSubjectSurvey('Ajena', [$other->id]),
            $this->openGeneralSurvey('Para todos', AudienceType::AllUsers),
            $this->generalSurvey('Borrador'),
        ];
        $closed = $this->openSubjectSurvey('Cerrada', [$this->player->id]);
        $this->lifecycle->close($closed);
        $ids[] = $closed;
        $submissions = $this->app->make(SubmissionService::class);

        $expected = array_values(array_map(
            static fn (SurveyId $id): string => $id->value,
            array_filter($ids, fn (SurveyId $id): bool => $submissions->stateFor($id, Respondent::account($this->player->id)) === SubmissionService::STATE_OPEN),
        ));
        $values = array_map(static fn (SurveyId $id): string => $id->value, $ids);

        $this->assertCount(3, $expected);
        $this->assertEqualsCanonicalizing($expected, $this->source->visibleSearchHits($values, $this->player));
    }

    public function test_ids_that_are_not_uuids_are_left_out_without_querying(): void
    {
        $mine = $this->openSubjectSurvey('Mía', [$this->player->id]);

        $this->assertSame([$mine->value], $this->source->visibleSearchHits(['not-a-uuid', $mine->value], $this->player));
        $this->assertSame([], $this->source->visibleSearchHits(['not-a-uuid'], $this->player));
    }

    /**
     * @return list<string>
     */
    private function listedIds(): array
    {
        $ids = [];
        foreach ($this->source->documents() as $document) {
            $ids[] = $document->id;
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function storedIds(): array
    {
        return array_values(array_map(strval(...), SearchDocumentModel::query()->where('type', 'surveys.surveys')->pluck('source_id')->all()));
    }

    private function changeStatus(SurveyId $id, SurveyStatus $status): void
    {
        $model = SurveyModel::query()->findOrFail($id->value);
        $model->status = $status->value;
        $model->save();
    }

    /**
     * @param  list<string>  $userIds
     * @param  list<SurveyGuestDTO>  $guests
     */
    private function openSubjectSurvey(string $title, array $userIds, ?string $description = null, array $guests = [], ?DateTimeImmutable $closesAt = null): SurveyId
    {
        ExampleThingSource::$audience = new SurveyAudienceDTO($userIds, $guests);
        $id = $this->lifecycle->createForSubject(
            ExampleThingSource::TYPE,
            'thing-1',
            $title,
            $this->definition(),
            anonymous: true,
            closesAt: $closesAt ?? now()->addDays(7)->toDateTimeImmutable(),
        );
        if ($description !== null) {
            $survey = $this->surveys->findOrFail($id);
            $survey->editDetails($title, $description, hasResponses: false);
            $this->surveys->save($survey);
        }
        $this->lifecycle->open($id, notify: false);

        return $id;
    }

    /**
     * @param  list<string>  $roles
     */
    private function openGeneralSurvey(string $title, AudienceType $audience, array $roles = [], bool $publicLink = false): SurveyId
    {
        $id = $this->generalSurvey($title, $audience, $roles, $publicLink);
        $this->lifecycle->open($id, notify: false);

        return $id;
    }

    /**
     * @param  list<string>  $roles
     */
    private function generalSurvey(string $title, AudienceType $audience = AudienceType::AllUsers, array $roles = [], bool $publicLink = false): SurveyId
    {
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: $title,
            description: null,
            definition: $this->definition(),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: $audience,
            audienceRoles: $roles,
            publicLinkEnabled: $publicLink,
            closesAt: now()->addDays(7)->toDateTimeImmutable(),
        );
        $this->surveys->save($survey);

        return $survey->id();
    }

    private function definition(): SurveyDefinition
    {
        return SurveyDefinition::fromArray(['sections' => [['id' => 's-1', 'questions' => [[
            'id' => 'q-1', 'type' => 'single_choice', 'title' => '¿Qué tal?', 'required' => true,
            'options' => [['id' => 'o-1', 'label' => 'Bien'], ['id' => 'o-2', 'label' => 'Muy bien']],
        ]]]]]);
    }
}
