<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Privacy;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Services\ResultsService;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Export\SurveyExportTable;
use Modules\Surveys\Notifications\SurveyClosingSummary;
use Modules\Surveys\SurveysServiceProvider;
use Modules\Surveys\Tests\Support\AnswersExampleSurveys;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The account name (`users.name`), usually the person's own full name, never leaves the team
 * (surveys#210). Nobody who answers here has a public name, and the whole of each answer is read, not only
 * what the page draws.
 */
final class AccountNameNeverShownTest extends ModuleTestCase
{
    use AnswersExampleSurveys;

    private const string UNNAMED = 'Participante sin nombre público';

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    /** Whoever organizes the thing without being part of the team */
    private UserModel $organizer;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        $this->createExamplePeople();
        $this->people = [
            UserModel::factory()->create(['name' => 'Unareal Secretísima', 'display_name' => null]),
            UserModel::factory()->create(['name' => 'Dosreal Secretísima', 'display_name' => " \u{A0}"]),
            UserModel::factory()->create(['name' => 'Tresreal Secretísima', 'display_name' => null]),
        ];
        $this->organizer = UserModel::factory()->create(['name' => 'Ana Cuenta', 'display_name' => 'Ana']);
        ExampleThingSource::$organizerIds = [$this->organizer->id];
        ExampleThingSource::$managers = [$this->organizer->id];
    }

    /**
     * Each kind of survey that says who answered what, and where its names are.
     *
     * @return iterable<string, array{string, string, array<int|string, int|string>}>
     */
    public static function surveysWithNames(): iterable
    {
        yield 'a poll' => ['poll', 'results.questions.0.buckets.0.voters', [self::UNNAMED, self::UNNAMED, self::UNNAMED]];
        yield 'a survey of dates' => ['dates', 'results.questions.0.availability.slots.0.yesNames', [self::UNNAMED, self::UNNAMED, self::UNNAMED]];
        yield 'a quiz' => ['quiz', 'results.quiz.leaderboard.0', ['name' => self::UNNAMED, 'points' => 2, 'rank' => 1]];
    }

    /**
     * @param  array<int|string, int|string>  $expected
     */
    #[DataProvider('surveysWithNames')]
    public function test_whoever_organizes_reads_no_account_name(string $survey, string $where, array $expected): void
    {
        $id = $this->answered($survey);

        $response = $this->actingAs($this->organizer)->get(route('surveys.manage.results', $id->value));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page->where('results.visible', true)->where($where, $expected));
        $this->assertNamesNobody($response);
    }

    #[TestWith(['poll'])]
    #[TestWith(['dates'])]
    #[TestWith(['quiz'])]
    public function test_whoever_answers_reads_no_account_name(string $survey): void
    {
        $id = $this->answered($survey);
        // Every page of one's own asks for a public name first
        $this->people[0]->forceFill(['display_name' => 'Eva'])->saveQuietly();

        $response = $this->actingAs($this->people[0])->get(route('surveys.respond', $id->value));

        $response->assertOk();
        foreach (['Dosreal', 'Tresreal'] as $somebodyElse) {
            $this->assertStringNotContainsString($somebodyElse, (string) $response->getContent());
        }
    }

    public function test_a_guest_goes_on_being_read_by_the_name_they_gave(): void
    {
        [$id, $opened] = $this->openPoll(anonymous: false);
        $this->app->make(SubmissionService::class)->submit($id, Respondent::guest($opened->guestTokens['guest-1']), ['q-1' => 'o-1']);
        ExampleThingSource::$managers = [$this->organizer->id];

        $this->actingAs($this->organizer)->get(route('surveys.manage.results', $id->value))
            ->assertInertia(fn (Assert $page) => $page->where('results.questions.0.buckets.0.voters', ['Invitada de ejemplo']));
    }

    public function test_no_other_page_of_the_organizer_carries_an_account_name(): void
    {
        $this->answered('poll');

        foreach ([
            route('surveys.subject', ['type' => ExampleThingSource::TYPE, 'subject' => 'thing-1']),
            route('surveys.manage.trends'),
            '/perfil',
            '/calendario',
        ] as $url) {
            $response = $this->actingAs($this->organizer)->get($url);
            $response->assertOk();
            $this->assertNamesNobody($response);
        }
    }

    #[TestWith(['poll'])]
    #[TestWith(['dates'])]
    #[TestWith(['quiz'])]
    public function test_the_mail_and_the_notice_on_closing_name_nobody(string $survey): void
    {
        Notification::fake();
        $id = $this->answered($survey);
        $surveys = $this->app->make(SurveyRepositoryInterface::class);
        $opened = $surveys->findOrFail($id);
        $opened->chooseClosingSummary(true);
        $surveys->save($opened);

        $this->app->make(SurveyLifecycleService::class)->close($id);

        Notification::assertSentTo($this->organizer, SurveyClosingSummary::class, function (SurveyClosingSummary $summary): bool {
            $this->assertNamesNobodyIn($summary->toMail($this->organizer)->render().print_r($summary->toSiteNotification($this->organizer), true).serialize($summary));

            return true;
        });
    }

    public function test_nothing_handed_to_the_core_carries_an_account_name(): void
    {
        $id = $this->answered('poll');
        $provider = $this->app->getProvider(SurveysServiceProvider::class);
        $this->assertInstanceOf(SurveysServiceProvider::class, $provider);
        $read = [];

        foreach ($provider->registerSearchSources() as $source) {
            $read[] = iterator_to_array($this->app->make($source)->documents(), false);
        }

        foreach ($provider->registerActivitySources() as $source) {
            $read[] = $this->app->make($source)->facts($id->value);
            $read[] = $this->app->make($source)->describe([$id->value], null);
        }

        $this->assertNamesNobodyIn(print_r($read, true));
    }

    /** The panel and its export are for the team, which goes on reading who answered */
    public function test_the_panel_still_says_who_answered(): void
    {
        $poll = $this->answered('poll');
        $quiz = $this->answered('quiz');
        $results = $this->app->make(ResultsService::class);

        $this->assertSame(['Dosreal Secretísima', 'Tresreal Secretísima', 'Unareal Secretísima'], $results->forPanel($poll)->questions[0]->buckets[0]->voters);
        $this->assertSame('Dosreal Secretísima', $results->forPanel($quiz)->quiz?->leaderboard[0]->name ?? null);
        $this->assertStringContainsString('Unareal Secretísima', print_r(iterator_to_array($this->app->make(SurveyExportTable::class)->build($poll)->rows, false), true));
    }

    private function answered(string $survey): SurveyId
    {
        [$kind, $question, $answer] = match ($survey) {
            'dates' => [SurveyKind::Availability, ['type' => 'availability', 'slots' => [['id' => 'd-1', 'date' => '2030-01-05'], ['id' => 'd-2', 'date' => '2030-01-06']]], ['d-1' => 'yes', 'd-2' => 'no']],
            'quiz' => [SurveyKind::Form, ['type' => 'single_choice', 'options' => [['id' => 'o-1', 'label' => 'Viernes'], ['id' => 'o-2', 'label' => 'Sábado']], 'correct_option_ids' => ['o-1'], 'points' => 2], 'o-1'],
            default => [SurveyKind::Poll, ['type' => 'single_choice', 'options' => [['id' => 'o-1', 'label' => 'Viernes'], ['id' => 'o-2', 'label' => 'Sábado']]], 'o-1'],
        };
        $definition = SurveyDefinition::fromArray([
            'sections' => [['id' => 's-1', 'questions' => [['id' => 'q-1', 'title' => '¿Qué día?', 'required' => true, ...$question]]]],
            ...($survey === 'quiz' ? ['quiz' => ['show_score' => true]] : []),
        ]);
        [$id] = $this->openExample($kind, $definition, false, ResultsSettings::defaultsFor($kind));

        foreach ($this->people as $person) {
            $this->app->make(SubmissionService::class)->submit($id, Respondent::account($person->id), ['q-1' => $answer]);
        }

        return $id;
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertNamesNobody(TestResponse $response): void
    {
        $this->assertNamesNobodyIn((string) $response->getContent());
    }

    private function assertNamesNobodyIn(string $content): void
    {
        foreach (['Unareal', 'Dosreal', 'Tresreal', 'Secretísima', 'Secret\u00edsima', 'Secret&iacute;sima'] as $piece) {
            $this->assertStringNotContainsString($piece, $content);
        }
    }
}
