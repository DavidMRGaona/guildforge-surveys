<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Http;

use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\DTOs\SurveyGuestDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerFileModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;
use Modules\Surveys\Tests\Support\ExampleFiles;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Modules\Surveys\Tests\Unit\Domain\Services\FileQuestionDefinitionTest;
use Modules\Surveys\Tests\Unit\Domain\Services\QuizDefinitionTest;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The preview of a survey as whoever answers it will see it: for whoever may see it in the
 * panel or manage its subject on the site, in any state. Sending checks the answers with the
 * same rules as a real response and keeps nothing.
 */
final class SurveyPreviewTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private UserModel $organizer;

    private UserModel $player;

    private SurveyRepositoryInterface $surveys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        Notification::fake();
        Storage::fake('local');
        ExampleThingSource::reset();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);

        $this->organizer = UserModel::factory()->create();
        $this->player = UserModel::factory()->create();
        ExampleThingSource::$organizerIds = [$this->organizer->id];
        ExampleThingSource::$managers = [$this->organizer->id];
        ExampleThingSource::$audience = new SurveyAudienceDTO(
            [$this->player->id],
            [new SurveyGuestDTO('guest-1', 'Invitada de ejemplo', 'invitada@example.test')],
        );
        $this->surveys = $this->app->make(SurveyRepositoryInterface::class);
        $this->travelTo(new DateTimeImmutable('2030-01-05T20:00:00+00:00'));
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    public function test_an_organizer_previews_a_draft_as_whoever_answers_will_see_it(): void
    {
        $id = $this->subjectSurvey();

        $this->actingAs($this->organizer)->get(route('surveys.preview', $id->value))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(fn (Assert $page) => $page
                ->component('Surveys/Respond', false)
                ->where('preview', true)
                ->where('state', 'open')
                ->where('survey.title', 'Valora la partida')
                ->where('subject.title', 'Partida de ejemplo')
                ->where('definition.sections.0.questions.0.id', 'q-1')
                ->where('submitUrl', route('surveys.preview.check', $id->value))
                ->where('seo.robots', fn (string $robots): bool => str_contains($robots, 'noindex'))
                ->missing('draftScope')
                ->missing('profileUrl')
                ->missing('results'));
    }

    public function test_the_organizers_editor_links_to_it_once_the_survey_is_saved(): void
    {
        $id = $this->subjectSurvey();

        $this->actingAs($this->organizer)->get(route('surveys.manage.edit', $id->value))
            ->assertInertia(fn (Assert $page) => $page->where('previewUrl', route('surveys.preview', $id->value)));
        $this->actingAs($this->organizer)->get(route('surveys.manage.create', [ExampleThingSource::TYPE, 'thing-1', 'encuesta']))
            ->assertInertia(fn (Assert $page) => $page->where('previewUrl', null));
    }

    public function test_it_keeps_the_correct_answers_of_a_quiz_out_of_the_page(): void
    {
        $data = QuizDefinitionTest::data();
        $data['quiz'] = ['show_correct_answers' => true];
        $id = $this->subjectSurvey(SurveyDefinition::fromArray($data));

        $this->actingAs($this->organizer)->get(route('surveys.preview', $id->value))
            ->assertInertia(fn (Assert $page) => $page
                ->where('definition.sections.0.questions.0.correct_option_ids', [])
                ->where('definition.sections.0.questions.0.points', null));
    }

    public function test_it_shows_an_open_or_closed_survey_too(): void
    {
        $id = $this->subjectSurvey();
        $lifecycle = $this->app->make(SurveyLifecycleService::class);
        $lifecycle->open($id);

        $this->actingAs($this->organizer)->get(route('surveys.preview', $id->value))
            ->assertInertia(fn (Assert $page) => $page->where('state', 'open')->where('preview', true));

        $lifecycle->close($id);

        $this->actingAs($this->organizer)->get(route('surveys.preview', $id->value))
            ->assertInertia(fn (Assert $page) => $page->where('state', 'open')->has('definition')->missing('results'));
    }

    public function test_whoever_may_see_the_survey_in_the_panel_previews_a_general_one(): void
    {
        $id = $this->generalSurvey();

        foreach (['surveys:surveys.manage', 'surveys:surveys.view_results', 'surveys:surveys.moderate'] as $permission) {
            $this->actingAs($this->userWith([$permission]))->get(route('surveys.preview', $id->value))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('preview', true)->missing('subject'));
        }
    }

    public function test_strangers_and_guests_never_see_it(): void
    {
        $id = $this->subjectSurvey();
        $stranger = UserModel::factory()->create();

        $this->actingAs($this->player)->get(route('surveys.preview', $id->value))->assertForbidden();
        $this->actingAs($stranger)->get(route('surveys.preview', $id->value))->assertForbidden();
        $this->actingAs($stranger)->post(route('surveys.preview.check', $id->value), ['answers' => ['q-1' => 'o-1']])->assertForbidden();
        $this->actingAs($this->organizer)->get(route('surveys.preview', (string) Str::uuid()))->assertNotFound();

        auth()->logout();
        $this->get(route('surveys.preview', $id->value))->assertRedirect(route('login'));
    }

    public function test_sending_valid_answers_keeps_nothing_and_says_so(): void
    {
        $id = $this->subjectSurvey();
        $lifecycle = $this->app->make(SurveyLifecycleService::class);
        $lifecycle->open($id);
        $recipients = SurveyRecipientModel::query()->orderBy('id')->get()->toArray();
        Notification::fake();

        $this->actingAs($this->organizer)
            ->post(route('surveys.preview.check', $id->value), ['answers' => ['q-1' => 'o-2']])
            ->assertRedirect(route('surveys.preview', $id->value))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('surveys.result', 'submitted');

        $this->assertSame(0, SurveyResponseModel::query()->count());
        $this->assertSame($recipients, SurveyRecipientModel::query()->orderBy('id')->get()->toArray());
        $this->assertSame(SurveyStatus::Open, $this->surveys->findOrFail($id)->status());
        Notification::assertNothingSent();

        $this->actingAs($this->organizer)->get(route('surveys.preview', $id->value))
            ->assertInertia(fn (Assert $page) => $page->where('result', 'submitted')->where('preview', true));
    }

    public function test_a_draft_stays_a_draft_after_sending(): void
    {
        $id = $this->subjectSurvey();

        $this->actingAs($this->organizer)
            ->post(route('surveys.preview.check', $id->value), ['answers' => ['q-1' => 'o-1']])
            ->assertSessionHasNoErrors();

        $this->assertSame(SurveyStatus::Draft, $this->surveys->findOrFail($id)->status());
        $this->assertSame(0, SurveyResponseModel::query()->count());
    }

    public function test_wrong_answers_come_back_on_their_questions_as_in_a_real_response(): void
    {
        $id = $this->subjectSurvey();

        $this->actingAs($this->organizer)
            ->from(route('surveys.preview', $id->value))
            ->post(route('surveys.preview.check', $id->value), ['answers' => ['q-1' => 'o-unknown']])
            ->assertRedirect(route('surveys.preview', $id->value))
            ->assertSessionHasErrors('answers.q-1');

        $this->actingAs($this->organizer)
            ->from(route('surveys.preview', $id->value))
            ->post(route('surveys.preview.check', $id->value), ['answers' => []])
            ->assertSessionHasErrors('answers.q-1');

        $this->assertSame(0, SurveyResponseModel::query()->count());
    }

    public function test_a_quiz_shows_the_score_it_would_get(): void
    {
        $data = QuizDefinitionTest::data();
        $data['quiz'] = ['show_correct_answers' => true];
        $id = $this->subjectSurvey(SurveyDefinition::fromArray($data));

        $this->actingAs($this->organizer)
            ->post(route('surveys.preview.check', $id->value), ['answers' => ['q-capital' => 'o-b', 'q-colours' => ['o-blue']]])
            ->assertRedirect(route('surveys.preview', $id->value));

        $this->actingAs($this->organizer)->get(route('surveys.preview', $id->value))
            ->assertInertia(fn (Assert $page) => $page
                ->where('quiz.points', 2)
                ->where('quiz.maxPoints', 5));
        $this->assertSame(0, SurveyResponseModel::query()->count());
    }

    public function test_a_file_is_checked_and_never_stored(): void
    {
        $id = $this->subjectSurvey(SurveyDefinition::fromArray(FileQuestionDefinitionTest::data()), anonymous: false);

        $this->actingAs($this->organizer)
            ->from(route('surveys.preview', $id->value))
            ->post(route('surveys.preview.check', $id->value), ['answers' => ['q-photo' => ExampleFiles::fakeImage()]])
            ->assertSessionHasErrors(['answers.q-photo' => __('surveys::messages.submission_errors.file_type')]);

        $this->actingAs($this->organizer)
            ->post(route('surveys.preview.check', $id->value), ['answers' => ['q-photo' => ExampleFiles::photo(), 'q-name' => 'Ana']])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, SurveyAnswerFileModel::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function subjectSurvey(?SurveyDefinition $definition = null, bool $anonymous = true): SurveyId
    {
        return $this->app->make(SurveyLifecycleService::class)->createForSubject(
            ExampleThingSource::TYPE,
            'thing-1',
            'Valora la partida',
            $definition ?? SurveyDefinition::fromArray(['sections' => [['id' => 's-1', 'questions' => [[
                'id' => 'q-1', 'type' => 'single_choice', 'title' => '¿Qué tal?', 'required' => true,
                'options' => [['id' => 'o-1', 'label' => 'Bien'], ['id' => 'o-2', 'label' => 'Muy bien']],
            ]]]]]),
            anonymous: $anonymous,
            closesAt: now()->addDays(7)->toDateTimeImmutable(),
        );
    }

    private function generalSurvey(): SurveyId
    {
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: 'Encuesta general de ejemplo',
            description: null,
            definition: SurveyDefinition::fromArray(['sections' => [['id' => 's-1', 'questions' => [[
                'id' => 'q-1', 'type' => 'short_text', 'title' => '¿Algo que contar?', 'required' => false,
            ]]]]]),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: AudienceType::AllUsers,
            closesAt: new DateTimeImmutable('2030-01-10T20:00:00+00:00'),
        );
        $this->surveys->save($survey);

        return $survey->id();
    }

    /**
     * @param  list<string>  $permissionKeys
     */
    private function userWith(array $permissionKeys): UserModel
    {
        $role = RoleModel::query()->create(['name' => 'tester_'.uniqid(), 'display_name' => 'Permissions tester']);
        foreach ($permissionKeys as $key) {
            $permission = PermissionModel::query()->firstOrCreate(['key' => $key], ['label' => $key, 'resource' => 'surveys', 'action' => substr($key, strrpos($key, '.') + 1), 'module' => 'surveys']);
            $role->permissions()->attach($permission->id);
        }

        $user = UserModel::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }
}
