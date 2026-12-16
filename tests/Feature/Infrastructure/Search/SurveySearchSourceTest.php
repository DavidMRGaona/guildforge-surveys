<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Infrastructure\Search;

use App\Application\Search\Services\SearchSourceRegistryInterface;
use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\DTOs\SurveyGuestDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\Search\Enums\SearchAudience;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Infrastructure\Search\Persistence\Eloquent\Models\SearchDocumentModel;
use DateTimeImmutable;
use Inertia\Testing\AssertableInertia as Assert;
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
 * Surveys in the site search: the open general surveys (every account, or association members),
 * found only by whoever may answer them with their account. Surveys of some roles or of a subject
 * are never indexed: the search counts would tell others they exist. The test queue is "sync", so
 * the after-commit refresh runs inside the test.
 */
final class SurveySearchSourceTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private SurveySearchSource $source;

    private SurveyLifecycleService $lifecycle;

    private SurveyRepositoryInterface $surveys;

    private UserModel $player;

    private UserModel $member;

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
        $this->member = UserModel::factory()->create();
        $this->member->roles()->attach(RoleModel::query()->where('name', 'socio')->value('id'));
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

    public function test_a_survey_for_every_account_has_its_title_and_description_and_never_its_questions(): void
    {
        $id = $this->open('Valora el año', description: "Cuéntanos qué tal\n\n  fue el año ");

        $document = $this->source->document($id->value);

        $this->assertNotNull($document);
        $this->assertSame($id->value, $document->id);
        $this->assertSame('Valora el año', $document->title);
        $this->assertSame('Cuéntanos qué tal fue el año', $document->body);
        $this->assertSame(route('surveys.respond', $id->value, false), $document->url);
        $this->assertSame(SearchAudience::Authenticated, $document->audience);
        $this->assertNull($document->meta);
        $this->assertNull($document->keywords);
        $this->assertStringNotContainsString('¿Qué tal?', $document->title.$document->body);
        $this->assertStringNotContainsString('Muy bien', $document->title.$document->body);
    }

    public function test_a_survey_for_association_members_is_stored_for_members(): void
    {
        $id = $this->open('Asamblea', AudienceType::AssociationMembers);

        $this->assertSame(SearchAudience::Members, $this->source->document($id->value)?->audience);
    }

    public function test_the_closing_date_ends_it_and_the_opening_date_publishes_it(): void
    {
        $id = $this->open('Con fecha');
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
        $draft = $this->draft('Borrador');
        $closed = $this->open('Cerrada');
        $this->lifecycle->close($closed);
        $pending = $this->open('En revisión');
        $this->changeStatus($pending, SurveyStatus::PendingReview);
        $late = $this->open('Fuera de plazo');
        $this->travelTo(now()->addDays(8));

        foreach ([$draft, $closed, $pending, $late] as $id) {
            $this->assertNull($this->source->document($id->value));
        }
        $this->assertSame([], $this->listedIds());
    }

    public function test_surveys_of_some_roles_or_of_a_subject_are_never_indexed(): void
    {
        $role = RoleModel::query()->create(['name' => 'junta', 'display_name' => 'Junta']);
        $this->player->roles()->attach($role->id);
        $roles = $this->open('Para la junta', AudienceType::Roles, roles: ['junta']);
        $subject = $this->openSubjectSurvey('De una partida', [$this->player->id]);

        foreach ([$roles, $subject] as $id) {
            $this->assertNull($this->source->document($id->value));
            // Not even when the person may answer it, should a stale or forged id come along
            $this->assertSame([], $this->source->visibleSearchHits([$id->value], $this->player));
        }
        $this->assertSame([], $this->listedIds());
        $this->assertSame([], $this->storedIds());
    }

    public function test_a_survey_answered_only_through_links_has_no_document(): void
    {
        $guests = $this->openSubjectSurvey('Solo invitaciones', [], guests: [new SurveyGuestDTO('guest-1', 'Invitada', 'invitada@example.com')]);
        // A members' survey nobody holds: only its public link answers it
        RoleModel::query()->where('name', 'socio')->firstOrFail()->users()->detach();
        $public = $this->open('Solo enlace', AudienceType::AssociationMembers, publicLink: true);

        $this->assertNull($this->source->document($guests->value));
        $this->assertNull($this->source->document($public->value));
        $this->assertSame([], $this->listedIds());
    }

    public function test_every_open_general_survey_sent_to_accounts_is_listed(): void
    {
        $everybody = $this->open('Para todos');
        $members = $this->open('Para socios', AudienceType::AssociationMembers);
        $this->draft('Borrador');
        $this->openSubjectSurvey('De una partida', [$this->player->id]);

        $this->assertEqualsCanonicalizing([$everybody->value, $members->value], $this->listedIds());
    }

    public function test_ids_that_are_not_uuids_or_unknown_have_no_document(): void
    {
        $this->assertNull($this->source->document('not-a-uuid'));
        $this->assertNull($this->source->document(SurveyId::generate()->value));
    }

    public function test_opening_a_survey_stores_its_document(): void
    {
        $id = $this->open('Recién abierta');

        $this->assertSame([$id->value], $this->storedIds());
        $this->assertSame('Recién abierta', SearchDocumentModel::query()->where('type', 'surveys.surveys')->value('title'));
    }

    public function test_closing_a_survey_forgets_its_document(): void
    {
        $id = $this->open('Se cierra');

        $this->lifecycle->close($id);

        $this->assertSame([], $this->storedIds());
    }

    public function test_a_survey_waiting_for_review_leaves_the_index_and_comes_back_when_open_again(): void
    {
        $id = $this->open('En revisión');

        $this->changeStatus($id, SurveyStatus::PendingReview);
        $this->assertSame([], $this->storedIds());

        $this->changeStatus($id, SurveyStatus::Open);
        $this->assertSame([$id->value], $this->storedIds());
    }

    public function test_editing_the_title_rewrites_its_document(): void
    {
        $id = $this->open('Título viejo');
        $survey = $this->surveys->findOrFail($id);

        $survey->editDetails('Título nuevo', 'Otra descripción', hasResponses: false);
        $this->surveys->save($survey);

        $stored = SearchDocumentModel::query()->where('type', 'surveys.surveys')->where('source_id', $id->value)->firstOrFail();
        $this->assertSame('Título nuevo', $stored->title);
        $this->assertSame('Otra descripción', $stored->body);
    }

    public function test_deleting_a_survey_forgets_its_document(): void
    {
        $id = $this->open('Se borra');

        $this->surveys->delete($id);

        $this->assertSame([], $this->storedIds());
    }

    public function test_only_whoever_may_answer_finds_it(): void
    {
        $everybody = $this->open('Para todos');
        $members = $this->open('Para socios', AudienceType::AssociationMembers);
        $latecomer = UserModel::factory()->create();

        $ids = [$everybody->value, $members->value];

        $this->assertSame([$everybody->value], $this->source->visibleSearchHits($ids, $this->player));
        $this->assertEqualsCanonicalizing($ids, $this->source->visibleSearchHits($ids, $this->member));
        // The audience is fixed when the survey opens: an account created later is not part of it
        $this->assertSame([], $this->source->visibleSearchHits($ids, $latecomer));
        $this->assertSame([], $this->source->visibleSearchHits($ids, null));
    }

    public function test_surveys_that_stopped_taking_responses_are_taken_away(): void
    {
        $closed = $this->open('Cerrada');
        $pending = $this->open('En revisión');
        $open = $this->open('Abierta', closesAt: now()->addDays(30)->toDateTimeImmutable());
        $late = $this->open('Fuera de plazo');
        // Changed behind the index's back, as a stale document would find them
        SurveyModel::query()->whereKey($closed->value)->update(['status' => SurveyStatus::Closed->value]);
        SurveyModel::query()->whereKey($pending->value)->update(['status' => SurveyStatus::PendingReview->value]);
        $this->travelTo(now()->addDays(8));

        $hits = $this->source->visibleSearchHits([$closed->value, $pending->value, $open->value, $late->value], $this->player);

        $this->assertSame([$open->value], $hits);
    }

    public function test_a_survey_already_answered_is_no_longer_found_by_whoever_answered_it(): void
    {
        $id = $this->open('Respondida');

        $this->app->make(SubmissionService::class)->submit($id, Respondent::account($this->player->id), ['q-1' => 'o-1']);

        $this->assertSame([], $this->source->visibleSearchHits([$id->value], $this->player));
        // The document stays for whoever still has to answer it
        $this->assertSame([$id->value], $this->source->visibleSearchHits([$id->value], $this->member));
        $this->assertSame([$id->value], $this->storedIds());
    }

    public function test_the_site_search_shows_it_only_to_whoever_may_answer(): void
    {
        $this->open('Valoración de dragones');
        $query = route('search.suggestions', ['q' => 'dragones']);

        $this->actingAs($this->player)->getJson($query)
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.type', 'surveys.surveys')
            ->assertJsonPath('results.0.typeLabel', 'Encuesta')
            ->assertJsonPath('results.0.title', 'Valoración de dragones')
            ->assertJsonPath('total', 1);

        // Created after the survey opened: the only match is on the page, so the check takes it
        // away and the count with it
        $this->actingAs(UserModel::factory()->create())->getJson($query)
            ->assertOk()
            ->assertExactJson(['results' => [], 'total' => 0]);

        auth()->logout();
        $this->getJson($query)->assertOk()->assertExactJson(['results' => [], 'total' => 0]);
    }

    public function test_the_search_counts_leave_out_surveys_of_roles_and_subjects_and_members_surveys_for_non_members(): void
    {
        $role = RoleModel::query()->create(['name' => 'junta', 'display_name' => 'Junta']);
        $this->member->roles()->attach($role->id);
        $this->open('Asamblea de dragones', AudienceType::AssociationMembers);
        $this->openSubjectSurvey('Partida de dragones', [$this->member->id]);
        // More than one page of suggestions: only the rows of the page shown are checked, so a
        // stored document would be counted from the next pages
        for ($i = 1; $i <= 7; $i++) {
            $this->open("Comité de dragones {$i}", AudienceType::Roles, roles: ['junta']);
        }
        $query = route('search.suggestions', ['q' => 'dragones']);

        // Not an association member: the members' survey is stored for members only, and the others
        // are not stored at all, however many matches there are
        $this->actingAs($this->player)->getJson($query)
            ->assertOk()
            ->assertExactJson(['results' => [], 'total' => 0]);

        $this->actingAs($this->member)->getJson($query)
            ->assertOk()
            ->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.title', 'Asamblea de dragones')
            ->assertJsonPath('total', 1);
    }

    public function test_an_account_outside_the_fixed_audience_still_counts_the_survey_from_another_tab(): void
    {
        // Accepted: the stored audience is the class the survey went to (every account), wider than
        // the accounts fixed when it opened. The check takes the row away, but a tab whose rows are
        // not of this type keeps its count: it tells the title and description of a survey for a
        // class this account already belongs to, and nothing to anybody outside it
        $this->open('Valoración de dragones');
        $latecomer = UserModel::factory()->create();

        $this->actingAs($latecomer)->get('/buscar?q=dragones')->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('total', 0)->has('results', 0)->where('tabs', [])
        );

        $this->actingAs($latecomer)->get('/buscar?q=dragones&tipo=articles')->assertOk()->assertInertia(
            fn (Assert $page) => $page
                ->has('results', 0)
                ->where('tabs.1.key', 'surveys.surveys')
                ->where('tabs.1.count', 1)
        );
    }

    public function test_a_survey_without_a_closing_date_is_found_while_open(): void
    {
        $id = $this->open('Sin fecha de cierre', withoutClosingDate: true);

        $document = $this->source->document($id->value);

        $this->assertNotNull($document);
        $this->assertNull($document->endsAt);
        $this->assertSame([$id->value], $this->listedIds());
        $this->travelTo(now()->addYear());
        $this->assertSame([$id->value], $this->source->visibleSearchHits([$id->value], $this->player));
    }

    public function test_it_finds_the_indexed_surveys_the_answering_page_opens_and_no_other(): void
    {
        $answered = $this->open('Respondida');
        $this->app->make(SubmissionService::class)->submit($answered, Respondent::account($this->player->id), ['q-1' => 'o-1']);
        $closed = $this->open('Cerrada');
        $this->lifecycle->close($closed);
        $ids = [
            $this->open('Para todos'),
            $this->open('Otra para todos'),
            $this->open('Para socios', AudienceType::AssociationMembers),
            $this->draft('Borrador'),
            $answered,
            $closed,
        ];
        $submissions = $this->app->make(SubmissionService::class);

        $expected = array_values(array_map(
            static fn (SurveyId $id): string => $id->value,
            array_filter($ids, fn (SurveyId $id): bool => $submissions->stateFor($id, Respondent::account($this->player->id)) === SubmissionService::STATE_OPEN),
        ));
        $values = array_map(static fn (SurveyId $id): string => $id->value, $ids);

        $this->assertCount(2, $expected);
        $this->assertEqualsCanonicalizing($expected, $this->source->visibleSearchHits($values, $this->player));
    }

    public function test_ids_that_are_not_uuids_are_left_out_without_querying(): void
    {
        $mine = $this->open('Mía');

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
     * @param  list<string>  $roles
     */
    private function open(
        string $title,
        AudienceType $audience = AudienceType::AllUsers,
        ?string $description = null,
        ?DateTimeImmutable $closesAt = null,
        array $roles = [],
        bool $publicLink = false,
        bool $withoutClosingDate = false,
    ): SurveyId {
        $id = $this->draft($title, $audience, $description, $closesAt, $roles, $publicLink, $withoutClosingDate);
        $this->lifecycle->open($id, notify: false);

        return $id;
    }

    /**
     * @param  list<string>  $roles
     */
    private function draft(
        string $title,
        AudienceType $audience = AudienceType::AllUsers,
        ?string $description = null,
        ?DateTimeImmutable $closesAt = null,
        array $roles = [],
        bool $publicLink = false,
        bool $withoutClosingDate = false,
    ): SurveyId {
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: $title,
            description: $description,
            definition: $this->definition(),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: $audience,
            audienceRoles: $roles,
            publicLinkEnabled: $publicLink,
            closesAt: $withoutClosingDate ? null : ($closesAt ?? now()->addDays(7)->toDateTimeImmutable()),
        );
        $this->surveys->save($survey);

        return $survey->id();
    }

    /**
     * @param  list<string>  $userIds
     * @param  list<SurveyGuestDTO>  $guests
     */
    private function openSubjectSurvey(string $title, array $userIds, array $guests = []): SurveyId
    {
        ExampleThingSource::$audience = new SurveyAudienceDTO($userIds, $guests);
        $id = $this->lifecycle->createForSubject(
            ExampleThingSource::TYPE,
            'thing-1',
            $title,
            $this->definition(),
            anonymous: true,
            closesAt: now()->addDays(7)->toDateTimeImmutable(),
        );
        $this->lifecycle->open($id, notify: false);

        return $id;
    }

    private function definition(): SurveyDefinition
    {
        return SurveyDefinition::fromArray(['sections' => [['id' => 's-1', 'questions' => [[
            'id' => 'q-1', 'type' => 'single_choice', 'title' => '¿Qué tal?', 'required' => true,
            'options' => [['id' => 'o-1', 'label' => 'Bien'], ['id' => 'o-2', 'label' => 'Muy bien']],
        ]]]]]);
    }
}
