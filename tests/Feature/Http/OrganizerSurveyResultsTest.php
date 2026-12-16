<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Http;

use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Services\AvailabilitySlotFormatter;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Entities\SurveyTemplate;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\Repositories\SurveyTemplateRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\Slot;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\SurveyTemplateId;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use Tests\Support\Analytics\InteractsWithUsageEvents;
use Tests\Support\Modules\ModuleTestCase;

final class OrganizerSurveyResultsTest extends ModuleTestCase
{
    use InteractsWithUsageEvents;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private UserModel $organizer;

    /** @var list<UserModel> */
    private array $players;

    private SurveyRepositoryInterface $surveys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        Notification::fake();
        ExampleThingSource::reset();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);

        $this->organizer = UserModel::factory()->create();
        $this->players = [UserModel::factory()->create(), UserModel::factory()->create(), UserModel::factory()->create()];
        ExampleThingSource::$organizerIds = [$this->organizer->id];
        ExampleThingSource::$managers = [$this->organizer->id];
        ExampleThingSource::$audience = new SurveyAudienceDTO(array_map(static fn (UserModel $player): string => $player->id, $this->players));
        $this->surveys = $this->app->make(SurveyRepositoryInterface::class);
        $this->travelTo(new DateTimeImmutable('2030-01-05T20:00:00+00:00'));
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    public function test_the_organizer_sees_the_results_of_a_named_survey_with_its_rate(): void
    {
        $survey = $this->opened(anonymous: false);
        $this->answer($survey, 0, 'si');

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Surveys/Manage/Results', false)
                ->where('results.visible', true)
                ->where('results.responses', 1)
                ->where('results.audienceSize', 3)
                ->where('results.questions.0.id', 'q-single')
                ->where('results.questions.0.chartType', 'bar')
                ->where('results.questions.0.chartTypes', ['bar', 'pie'])
                ->where('results.questions.1.texts', ['Muy bien'])
                ->where('settingsUrl', route('surveys.manage.results.update', $survey->id()->value))
                // The results already show each question
                ->where('questions', null));
    }

    public function test_opening_the_results_page_counts_each_time_and_nothing_else(): void
    {
        $survey = $this->opened(anonymous: false);
        $this->answer($survey, 0, 'si');
        $usage = $this->fakeUsageEvents();

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))->assertOk();
        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))->assertOk();

        $usage->assertRecorded('surveys.results.viewed', ['viewer' => 'organizer', 'subject_type' => 'other'], 2);
        $usage->assertNothingUndeclared();
    }

    public function test_results_that_are_not_shown_count_nothing(): void
    {
        $survey = $this->opened(anonymous: true);
        $this->answer($survey, 0, 'si');
        $usage = $this->fakeUsageEvents();

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))
            ->assertInertia(fn (Assert $page) => $page->where('results.visible', false));

        $usage->assertNothingRecorded();
    }

    public function test_an_anonymous_open_survey_waits_until_it_closes(): void
    {
        $survey = $this->opened(anonymous: true);
        foreach ([0, 1, 2] as $player) {
            $this->answer($survey, $player, 'si');
        }

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))
            ->assertInertia(fn (Assert $page) => $page
                ->where('results.visible', false)
                ->where('results.hiddenReason', 'not_closed')
                ->where('results.questions', []));
    }

    public function test_the_organizer_sees_the_questions_sent_while_the_results_wait(): void
    {
        $survey = $this->opened(anonymous: true);
        $this->answer($survey, 0, 'si');

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))
            ->assertInertia(fn (Assert $page) => $page
                ->where('results.visible', false)
                ->where('results.questions', [])
                ->has('questions', 2)
                ->has('questions.0', fn (Assert $question) => $question
                    ->where('id', 'q-single')
                    ->where('title', '¿Repetirías?')
                    ->where('help', null)
                    ->where('type', 'single_choice')
                    ->where('required', true)
                    ->where('options', ['Sí', 'No'])
                    ->where('allowOther', false)
                    ->where('rows', [])
                    ->where('columns', [])
                    ->where('scale', null)
                    ->where('stars', null))
                ->where('questions.1.id', 'q-text')
                ->where('questions.1.type', 'paragraph')
                ->where('questions.1.required', false)
                ->where('questions.1.options', []));
    }

    public function test_the_questions_below_the_minimum_are_shown_too(): void
    {
        $survey = $this->opened(anonymous: true);
        $this->answer($survey, 0, 'si');
        $survey->close(now()->toDateTimeImmutable());
        $this->surveys->save($survey);

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))
            ->assertInertia(fn (Assert $page) => $page
                ->where('results.hiddenReason', 'below_minimum')
                ->has('questions', 2));
    }

    public function test_the_questions_carry_no_answer_and_no_count(): void
    {
        $survey = $this->opened(anonymous: true);
        foreach ([0, 1, 2] as $player) {
            $this->answer($survey, $player, 'si');
        }

        $page = $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))->viewData('page');
        $this->assertIsArray($page);
        $questions = $page['props']['questions'];
        $this->assertIsArray($questions);

        $encoded = (string) json_encode($questions);
        $this->assertStringNotContainsString('Muy bien', $encoded);
        foreach ($questions as $question) {
            $this->assertIsArray($question);
            $this->assertSame(['id', 'title', 'help', 'type', 'required', 'options', 'allowOther', 'rows', 'columns', 'scale', 'stars'], array_keys($question));
        }
    }

    public function test_every_kind_of_question_shows_its_options(): void
    {
        $survey = $this->opened(anonymous: true, definition: SurveyDefinitionTest::everyTypeDefinition());

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))
            ->assertInertia(fn (Assert $page) => $page
                ->has('questions', 11)
                ->where('questions.2.id', 'q-single')
                ->where('questions.2.options', ['Uno', 'Dos'])
                ->where('questions.2.allowOther', true)
                ->where('questions.5.id', 'q-scale')
                ->where('questions.5.scale', ['min' => 1, 'max' => 5, 'minLabel' => 'Nada', 'maxLabel' => 'Mucho'])
                ->where('questions.6.stars', 5)
                ->where('questions.9.id', 'q-grid')
                ->where('questions.9.rows', ['Ambiente', 'Ritmo'])
                ->where('questions.9.columns', ['Mal', 'Bien'])
                ->where('questions.10.options', ['Rol', 'Wargames', 'Tablero']));
    }

    public function test_dates_and_files_are_shown_without_anything_sent(): void
    {
        $definition = SurveyDefinitionTest::everyTypeDefinition();
        $definition['sections'][] = [
            'id' => 's-3',
            'title' => null,
            'description' => null,
            'next' => null,
            'questions' => [
                [
                    'id' => 'q-dates', 'key' => null, 'type' => 'availability', 'title' => '¿Qué día te viene bien?', 'help' => null, 'required' => false,
                    'slots' => [['id' => 'd-1', 'date' => '2030-01-12'], ['id' => 'd-2', 'starts_at' => '2030-01-17T17:00:00+00:00']],
                ],
                [
                    'id' => 'q-file', 'key' => null, 'type' => 'file', 'title' => 'Una foto de la mesa', 'help' => null, 'required' => false,
                    'file' => ['accept' => ['image'], 'max_mb' => 5],
                ],
            ],
        ];
        $survey = $this->opened(anonymous: true, definition: $definition);
        $slots = $this->app->make(AvailabilitySlotFormatter::class);

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))
            ->assertInertia(fn (Assert $page) => $page
                ->has('questions', 13)
                ->where('questions.11.id', 'q-dates')
                ->where('questions.11.type', 'availability')
                ->where('questions.11.options', [$slots->label(new Slot('d-1', date: '2030-01-12')), $slots->label(new Slot('d-2', startsAt: '2030-01-17T17:00:00+00:00'))])
                ->where('questions.12.id', 'q-file')
                ->where('questions.12.type', 'file')
                ->where('questions.12.options', []));
    }

    public function test_whoever_answered_still_cannot_open_the_page(): void
    {
        $survey = $this->opened(anonymous: true);
        $this->answer($survey, 0, 'si');

        $this->actingAs($this->players[0])->get(route('surveys.manage.results', $survey->id()->value))->assertForbidden();
        $this->app->make('auth')->forgetGuards();
        $this->get(route('surveys.manage.results', $survey->id()->value))->assertRedirect();
    }

    public function test_strangers_cannot_see_or_configure_the_results(): void
    {
        $survey = $this->opened(anonymous: false);
        $stranger = UserModel::factory()->create();

        $this->actingAs($stranger)->get(route('surveys.manage.results', $survey->id()->value))->assertForbidden();
        $this->actingAs($stranger)->put(route('surveys.manage.results.update', $survey->id()->value), ['chart_types' => [], 'hidden_question_ids' => []])->assertForbidden();
    }

    public function test_a_survey_never_sent_has_no_results_page_yet(): void
    {
        $survey = $this->offered(anonymous: false);

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))->assertNotFound();
    }

    public function test_the_organizer_picks_charts_and_hides_questions(): void
    {
        $survey = $this->opened(anonymous: false);

        $this->actingAs($this->organizer)
            ->put(route('surveys.manage.results.update', $survey->id()->value), [
                'chart_types' => ['q-single' => 'pie', 'q-text' => 'pie', 'unknown' => 'bar'],
                'hidden_question_ids' => ['q-text', 'unknown'],
            ])
            ->assertRedirect()
            ->assertSessionHas('success', __('surveys::messages.manage.results_saved'));

        $results = $this->surveys->findOrFail($survey->id())->results();
        // Only a chart the question can draw is kept, and only questions it has
        $this->assertSame(['q-single' => 'pie'], $results->chartTypes);
        $this->assertSame(['q-text'], $results->hiddenQuestionIds);
        $this->assertFalse($results->liveResults);
    }

    public function test_a_question_left_out_of_the_request_keeps_its_chart(): void
    {
        $survey = $this->opened(anonymous: false);
        $this->actingAs($this->organizer)->put(route('surveys.manage.results.update', $survey->id()->value), [
            'chart_types' => ['q-single' => 'pie'],
            'hidden_question_ids' => [],
        ]);

        // Hidden now, so the page no longer sends its chart
        $this->actingAs($this->organizer)->put(route('surveys.manage.results.update', $survey->id()->value), [
            'chart_types' => [],
            'hidden_question_ids' => ['q-single'],
        ]);

        $results = $this->surveys->findOrFail($survey->id())->results();
        $this->assertSame(['q-single' => 'pie'], $results->chartTypes);
        $this->assertSame(['q-single'], $results->hiddenQuestionIds);
    }

    public function test_hidden_questions_are_left_out_and_listed_to_show_them_again(): void
    {
        $survey = $this->opened(anonymous: false);
        $this->actingAs($this->organizer)->put(route('surveys.manage.results.update', $survey->id()->value), [
            'hidden_question_ids' => ['q-text'],
        ]);

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $survey->id()->value))
            ->assertInertia(fn (Assert $page) => $page
                ->has('results.questions', 1)
                ->where('results.questions.0.id', 'q-single')
                ->where('hiddenQuestions', [['id' => 'q-text', 'title' => 'Comentarios']]));
    }

    private function answer(Survey $survey, int $player, string $option): void
    {
        $this->app->make(SubmissionService::class)->submit(
            $survey->id(),
            Respondent::account($this->players[$player]->id),
            ['q-single' => $option, 'q-text' => 'Muy bien'],
        );
    }

    /**
     * @param  array<string, mixed>|null  $definition
     */
    private function opened(bool $anonymous, ?array $definition = null): Survey
    {
        $survey = $this->offered($anonymous, $definition);
        $this->app->make(SurveyLifecycleService::class)->open($survey->id());

        return $this->surveys->findOrFail($survey->id());
    }

    /**
     * @param  array<string, mixed>|null  $definition
     */
    private function offered(bool $anonymous, ?array $definition = null): Survey
    {
        $template = new SurveyTemplate(
            SurveyTemplateId::generate(),
            'Valoración de ejemplo',
            null,
            SurveyKind::Form,
            SurveyDefinition::fromArray($definition ?? ['sections' => [[
                'id' => 's-1',
                'title' => null,
                'description' => null,
                'questions' => [
                    [
                        'id' => 'q-single', 'key' => null, 'type' => 'single_choice', 'title' => '¿Repetirías?', 'help' => null, 'required' => true,
                        'options' => [['id' => 'si', 'label' => 'Sí'], ['id' => 'no', 'label' => 'No']],
                        'allow_other' => false, 'scale' => null, 'stars' => null, 'grid' => null,
                    ],
                    [
                        'id' => 'q-text', 'key' => null, 'type' => 'paragraph', 'title' => 'Comentarios', 'help' => null, 'required' => false,
                        'options' => [], 'allow_other' => false, 'scale' => null, 'stars' => null, 'grid' => null,
                    ],
                ],
            ]]]),
        );
        $this->app->make(SurveyTemplateRepositoryInterface::class)->save($template);

        return $this->app->make(SurveyLifecycleService::class)
            ->createFromTemplateForSubject(ExampleThingSource::TYPE, 'thing-1', $template, anonymous: $anonymous, durationDays: 7, subjectEndKey: null);
    }
}
