<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Analytics;

use DateTimeImmutable;
use Modules\Surveys\Application\Analytics\SurveysUsageEvents;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Services\ResultsService;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\PublicLinkMode;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Exceptions\InvalidSubmissionException;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SubjectSnapshot;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\SurveysServiceProvider;
use Modules\Surveys\Tests\Support\AnswersExampleSurveys;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Tests\Support\Analytics\InteractsWithUsageEvents;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What the module reports to the site's usage analytics (core#943): responses sent, results
 * opened and surveys published. Nothing about the answers, the title or who.
 */
final class SurveysUsageEventsTest extends ModuleTestCase
{
    use AnswersExampleSurveys;
    use InteractsWithUsageEvents;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createExamplePeople();
    }

    public function test_the_declarations_are_valid(): void
    {
        $this->assertUsageEventsAreValid(new SurveysServiceProvider($this->app));
    }

    public function test_the_subject_type_is_a_closed_choice(): void
    {
        $this->assertSame('general', SurveysUsageEvents::subjectType(null));
        foreach (['game-table', 'campaign', 'campaign-session', 'event'] as $type) {
            $this->assertSame($type, SurveysUsageEvents::subjectType($this->subject($type)));
        }
        $this->assertSame('other', SurveysUsageEvents::subjectType($this->subject('tournaments.round')));
    }

    public function test_a_response_counts_the_questions_and_nothing_of_the_answers(): void
    {
        [$id] = $this->openPoll(anonymous: false);
        $usage = $this->fakeUsageEvents();

        $this->app->make(SubmissionService::class)->submit($id, Respondent::account($this->people[0]->id), ['q-1' => 'o-2']);

        $usage->assertRecorded('surveys.response.submitted', ['subject_type' => 'other', 'questions_bucket' => '1']);
        $usage->assertNothingUndeclared();
        $this->assertStringNotContainsString('o-2', (string) json_encode($usage->recorded()));
    }

    public function test_a_guest_and_a_public_link_response_count_too(): void
    {
        [$id, $opened] = $this->openPoll(anonymous: true, publicLink: true);
        $usage = $this->fakeUsageEvents();
        $submissions = $this->app->make(SubmissionService::class);

        $submissions->submit($id, Respondent::guest($opened->guestTokens['guest-1']), ['q-1' => 'o-1']);
        $submissions->submit($id, Respondent::publicLink((string) $opened->publicToken), ['q-1' => 'o-1']);

        $usage->assertRecorded('surveys.response.submitted', null, 2);
        $usage->assertNothingUndeclared();
    }

    public function test_a_refused_response_counts_nothing(): void
    {
        [$id] = $this->openPoll(anonymous: false);
        $usage = $this->fakeUsageEvents();

        try {
            $this->app->make(SubmissionService::class)->submit($id, Respondent::account($this->people[0]->id), ['q-1' => 'unknown']);
            $this->fail('The answer was invalid.');
        } catch (InvalidSubmissionException) {
            // Refused
        }

        $usage->assertNothingRecorded();
    }

    public function test_reading_the_results_never_records_by_itself(): void
    {
        [$id] = $this->openExample(SurveyKind::Poll, $this->poll(), false, new ResultsSettings(liveResults: true, visibleToRespondents: true));
        $usage = $this->fakeUsageEvents();
        $results = $this->app->make(ResultsService::class);

        $results->forPanel($id);
        $results->forOrganizer($id);
        $results->forRespondents($id);

        $usage->assertNothingRecorded();
    }

    public function test_the_page_that_shows_the_results_records_the_view(): void
    {
        [$id] = $this->openExample(SurveyKind::Poll, $this->poll(), false, new ResultsSettings(liveResults: true, visibleToRespondents: true));
        $usage = $this->fakeUsageEvents();

        $this->actingAs($this->people[0])->get(route('surveys.respond', $id->value))->assertOk();
        $this->app->make(SubmissionService::class)->submit($id, Respondent::account($this->people[0]->id), ['q-1' => 'o-1']);
        $usage->assertNotRecorded('surveys.results.viewed');
        $this->actingAs($this->people[0])->get(route('surveys.respond', $id->value))->assertOk();

        $usage->assertRecorded('surveys.results.viewed', ['viewer' => 'respondent', 'subject_type' => 'other']);
    }

    public function test_results_not_shared_with_respondents_record_nothing(): void
    {
        [$id] = $this->openExample(SurveyKind::Poll, $this->poll(), false, new ResultsSettings(liveResults: true, visibleToRespondents: false));
        $this->app->make(SubmissionService::class)->submit($id, Respondent::account($this->people[0]->id), ['q-1' => 'o-1']);
        $usage = $this->fakeUsageEvents();

        $this->actingAs($this->people[0])->get(route('surveys.respond', $id->value))->assertOk();

        $usage->assertNothingRecorded();
    }

    public function test_opening_counts_the_subject_and_the_kind_and_only_once(): void
    {
        $survey = $this->draft(withSubject: true);
        $usage = $this->fakeUsageEvents();
        $lifecycle = $this->app->make(SurveyLifecycleService::class);

        $lifecycle->open($survey->id());
        // Back to draft with its opening kept (as after a review that sent it back): opening again is a repeat
        SurveyModel::query()->whereKey($survey->id()->value)->update(['status' => 'draft']);
        $lifecycle->open($survey->id());

        $usage->assertRecorded('surveys.survey.opened', ['subject_type' => 'other', 'kind' => 'poll'], 1);
        $usage->assertNothingUndeclared();
    }

    public function test_a_survey_without_subject_is_general(): void
    {
        $survey = $this->draft(withSubject: false);
        $usage = $this->fakeUsageEvents();

        $this->app->make(SurveyLifecycleService::class)->open($survey->id());

        $usage->assertRecorded('surveys.survey.opened', ['subject_type' => 'general', 'kind' => 'poll']);
    }

    public function test_an_opening_that_fails_counts_nothing(): void
    {
        $usage = $this->fakeUsageEvents();

        try {
            $this->app->make(SurveyLifecycleService::class)->open(SurveyId::generate());
        } catch (\Throwable) {
            // Not found
        }

        $usage->assertNothingRecorded();
    }

    private function subject(string $type): SubjectSnapshot
    {
        return new SubjectSnapshot($type, 'thing-1', 'Título', null, null, [], [], null);
    }

    private function poll(): SurveyDefinition
    {
        return SurveyDefinition::fromArray(['sections' => [['id' => 's-1', 'questions' => [[
            'id' => 'q-1', 'type' => 'single_choice', 'title' => '¿Qué día?', 'required' => true,
            'options' => [['id' => 'o-1', 'label' => 'Viernes'], ['id' => 'o-2', 'label' => 'Sábado']],
        ]]]]]);
    }

    private function draft(bool $withSubject): Survey
    {
        $subject = $withSubject ? $this->subject(ExampleThingSource::TYPE) : null;
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Poll,
            title: 'Encuesta de ejemplo',
            description: null,
            definition: $this->poll(),
            anonymous: false,
            results: ResultsSettings::defaultsFor(SurveyKind::Poll),
            audienceType: $withSubject ? AudienceType::Subject : AudienceType::AllUsers,
            subject: $subject,
            closesAt: new DateTimeImmutable('+7 days'),
            publicLinkMode: PublicLinkMode::Open,
        );
        $this->app->make(SurveyRepositoryInterface::class)->save($survey);

        return $survey;
    }
}
