<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\PeriodTotals;

use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Activity\CountedResponses;
use Modules\Surveys\Infrastructure\Activity\ResponseActivitySource;
use Modules\Surveys\Infrastructure\PeriodTotals\SurveysPeriodTotalsSource;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Tests\Support\AnswersExampleSurveys;
use Modules\Surveys\Tests\Support\BuildsActivityResponses;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\PeriodTotals\PeriodTotalsSourceTestCase;

/**
 * How many surveys were answered in a period and how many responses came in (core#1333,
 * surveys#209): everything that was really sent and answered, whoever it was sent to and whoever
 * answered, only as figures.
 */
final class SurveysPeriodTotalsSourceTest extends PeriodTotalsSourceTestCase
{
    use AnswersExampleSurveys;
    use BuildsActivityResponses;

    protected ?string $moduleName = 'surveys';

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    protected function periodTotalsSource(): PeriodTotalsSourceInterface
    {
        return $this->app->make(SurveysPeriodTotalsSource::class);
    }

    /** An anonymous survey for association members: neither of the two may ever reach the activity contract */
    protected function createCountedInPeriodTotals(DateTimeImmutable $at): void
    {
        $survey = $this->sentSurvey(['anonymous' => true, 'audience_type' => 'association_members']);

        $this->activityResponse($survey, day: $this->dayOf($at));
    }

    protected function createUncountedInPeriodTotals(DateTimeImmutable $at): void
    {
        $day = $this->dayOf($at);

        // Never sent: a draft, and a survey still waiting for its first approval
        $this->activityResponse($this->activitySurvey(['status' => 'draft']), day: $day);
        $this->activityResponse($this->activitySurvey(['status' => 'pending_review']), day: $day);

        // Sent, and nobody has answered it
        $this->invite($this->sentSurvey(), UserModel::factory()->create());

        // Deleted by hand: its responses go with it
        $deleted = $this->sentSurvey();
        $this->activityResponse($deleted, day: $day);
        $deleted->delete();
    }

    public function test_the_source_has_two_totals_with_fixed_names_in_both_languages(): void
    {
        $this->assertSame('surveys.activity', $this->periodTotalsSource()->type());

        $this->app->setLocale('es');
        $this->assertSame('Encuestas', $this->periodTotalsSource()->label());
        $this->assertSame(
            ['answered_surveys' => 'Encuestas con respuestas', 'responses' => 'Respuestas recibidas'],
            array_column($this->periodTotalsSource()->totals($this->year(2030)), 'label', 'key'),
        );

        $this->app->setLocale('en');
        $this->assertSame('Surveys', $this->periodTotalsSource()->label());
        $this->assertSame(
            ['answered_surveys' => 'Surveys with responses', 'responses' => 'Responses received'],
            array_column($this->periodTotalsSource()->totals($this->year(2030)), 'label', 'key'),
        );
    }

    public function test_a_survey_counts_once_however_many_responses_it_gets(): void
    {
        $survey = $this->sentSurvey();
        $this->activityResponse($survey);
        $this->activityResponse($survey);
        $this->activityResponse($survey, day: '2030-10-01');
        $this->activityResponse($this->sentSurvey());

        $this->assertFigures(surveys: 2, responses: 4);
    }

    public function test_a_survey_answered_in_two_periods_counts_in_both_with_the_responses_of_each(): void
    {
        $survey = $this->sentSurvey();
        $this->activityResponse($survey, day: '2030-12-30');
        $this->activityResponse($survey, day: '2030-12-31');
        $this->activityResponse($survey, day: '2031-01-01');

        $this->assertFigures(surveys: 1, responses: 2);
        $this->assertFigures(surveys: 1, responses: 1, year: 2031);
        $this->assertFigures(surveys: 0, responses: 0, year: 2029);
    }

    /**
     * @param  array<string, mixed>  $survey
     */
    #[DataProvider('surveysThatWereSent')]
    public function test_every_survey_that_was_sent_counts(array $survey): void
    {
        $this->activityResponse($this->sentSurvey($survey));

        $this->assertFigures(surveys: 1, responses: 1);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function surveysThatWereSent(): iterable
    {
        yield 'open, for every account' => [[]];
        yield 'closed' => [['status' => 'closed']];
        yield 'anonymous' => [['anonymous' => true]];
        yield 'for association members' => [['audience_type' => 'association_members']];
        yield 'for some roles' => [['audience_type' => 'roles', 'audience_roles' => ['junta']]];
        yield 'for the people of a subject' => [['audience_type' => 'subject']];
        yield 'a quick poll' => [['kind' => 'poll']];
        yield 'an availability survey' => [['kind' => 'availability']];
        yield 'changed while open and paused until it is reviewed' => [['status' => 'pending_review']];
        yield 'changed while open and rejected, a draft again' => [['status' => 'draft']];
    }

    public function test_a_response_counts_whoever_gave_it(): void
    {
        $survey = $this->sentSurvey();
        $deleted = UserModel::factory()->create();
        $this->activityResponse($survey, UserModel::factory()->create());
        $this->activityResponse($survey, UserModel::factory()->create(['anonymized_at' => now()]));
        $this->activityResponse($survey, $deleted);
        $this->activityResponse($survey, guestName: 'Invitada de ejemplo');
        // Through the open public link, with no participation
        $this->activityResponse($survey)->update(['verified' => false]);
        // Its person, texts and files were taken away
        $this->activityResponse($survey)->update(['person_removed' => true]);
        $deleted->forceDelete();

        $this->assertFigures(surveys: 1, responses: 6);
    }

    /** The display day of the response decides the year, as people see it, not the stored instant */
    public function test_a_real_response_counts_on_the_day_people_see(): void
    {
        $this->useUtcStorage();
        $this->createExamplePeople();
        $this->travelTo(new DateTimeImmutable('2030-12-31T22:30:00+00:00'));
        [$id] = $this->openPoll(anonymous: true);

        $this->answerPoll($id, 0);
        $this->assertFigures(surveys: 1, responses: 1);
        $this->assertFigures(surveys: 0, responses: 0, year: 2031);

        // Still 2030 in UTC, already 2031 in Madrid
        $this->travelTo(new DateTimeImmutable('2030-12-31T23:30:00+00:00'));
        $this->answerPoll($id, 1);
        $this->assertFigures(surveys: 1, responses: 1);
        $this->assertFigures(surveys: 1, responses: 1, year: 2031);
    }

    public function test_changing_an_answered_survey_never_takes_its_responses_out_of_the_figures(): void
    {
        $this->createExamplePeople();
        $this->travelTo(new DateTimeImmutable('2030-03-04T12:00:00+00:00'));
        [$id] = $this->openPoll(anonymous: false);
        $this->answerPoll($id, 0);
        $surveys = $this->app->make(SurveyRepositoryInterface::class);
        $organizer = $this->people[2]->id;

        $survey = $surveys->findOrFail($id);
        $survey->submitForReview($organizer, now()->toDateTimeImmutable());
        $surveys->save($survey);
        $this->assertSame('pending_review', SurveyModel::query()->findOrFail($id->value)->status);
        $this->assertFigures(surveys: 1, responses: 1);

        $survey = $surveys->findOrFail($id);
        $survey->reject($organizer, 'Motivo de ejemplo', now()->toDateTimeImmutable());
        $surveys->save($survey);
        $this->assertSame('draft', SurveyModel::query()->findOrFail($id->value)->status);
        $this->assertFigures(surveys: 1, responses: 1);
    }

    /** What a preview sends is checked and kept nowhere */
    public function test_trying_a_survey_in_its_preview_counts_nothing(): void
    {
        $this->createExamplePeople();
        ExampleThingSource::$organizerIds = [$this->people[0]->id];
        ExampleThingSource::$managers = [$this->people[0]->id];
        $this->travelTo(new DateTimeImmutable('2030-03-04T12:00:00+00:00'));
        [$id] = $this->openPoll(anonymous: false);

        $this->actingAs($this->people[0])
            ->post(route('surveys.preview.check', $id->value), ['answers' => ['q-1' => 'o-1']])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertFigures(surveys: 0, responses: 0);
    }

    public function test_deleting_a_survey_takes_its_responses_out_of_the_figures(): void
    {
        $survey = $this->sentSurvey();
        $this->activityResponse($survey);
        $this->activityResponse($this->sentSurvey());
        $this->assertFigures(surveys: 2, responses: 2);

        $survey->delete();

        $this->assertFigures(surveys: 1, responses: 1);
    }

    /** A year may hold thousands of responses: each total is one count, and no row is ever read for it */
    public function test_each_total_is_counted_in_the_database_without_reading_any_row(): void
    {
        $survey = $this->sentSurvey();
        $this->activityResponse($survey);
        $this->activityResponse($survey);
        $source = $this->periodTotalsSource();
        $year = $this->year(2030);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $totals = $source->totals($year);

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $this->assertCount(count($totals), $queries);

        foreach ($totals as $position => $total) {
            $this->assertStringStartsWith('select count(', $queries[$position], "«{$total->key}» reads the rows to count them.");
            $this->assertStringNotContainsString('group by', $queries[$position], "«{$total->key}» reads a row per group.");
        }
    }

    /**
     * Never a 0: whoever reads the report could not see that something is missing. Each query fails
     * on its own, since the first failure hides whatever the other total does with one.
     */
    #[TestWith([1])]
    #[TestWith([2])]
    public function test_a_total_that_cannot_be_counted_is_never_a_zero(int $failing): void
    {
        $asked = 0;
        DB::connection()->beforeExecuting(static function (string $query) use (&$asked, $failing): void {
            if (str_contains($query, 'surveys_responses') && ++$asked === $failing) {
                throw new LogicException('The query fails.');
            }
        });

        $this->expectExceptionObject(new LogicException('The query fails.'));

        $this->periodTotalsSource()->totals($this->year(2030));
    }

    /** What the achievements are built on keeps its own, stricter rule */
    public function test_what_counts_here_still_never_reaches_the_activity_contract(): void
    {
        $this->activityResponse($this->sentSurvey(['anonymous' => true]));
        $this->activityResponse($this->sentSurvey(['audience_type' => 'association_members']), UserModel::factory()->create());
        $this->activityResponse($this->sentSurvey(), guestName: 'Invitada de ejemplo');

        $this->assertFigures(surveys: 3, responses: 3);
        $this->assertSame(0, $this->app->make(CountedResponses::class)->responses()->count());
        $this->assertSame([], $this->app->make(ResponseActivitySource::class)->history(null, 50)->subjects);
    }

    /**
     * A survey that was sent: `opens_at` is written the first time it opens and never taken away.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function sentSurvey(array $overrides = []): SurveyModel
    {
        return $this->activitySurvey(['opens_at' => new DateTimeImmutable('2025-01-01T12:00:00+00:00'), ...$overrides]);
    }

    private function answerPoll(SurveyId $id, int $person): void
    {
        $this->app->make(SubmissionService::class)->submit($id, Respondent::account($this->people[$person]->id), ['q-1' => 'o-1']);
    }

    private function dayOf(DateTimeImmutable $at): string
    {
        return $this->app->make(TimezoneServiceInterface::class)->toDisplay($at)->format('Y-m-d');
    }

    private function year(int $year): ActivityPeriod
    {
        $timezone = $this->app->make(TimezoneServiceInterface::class);

        return new ActivityPeriod(
            $timezone->fromDisplayWallTime("{$year}-01-01 00:00"),
            $timezone->fromDisplayWallTime(($year + 1).'-01-01 00:00'),
        );
    }

    private function assertFigures(int $surveys, int $responses, int $year = 2030): void
    {
        $this->assertSame(
            ['answered_surveys' => $surveys, 'responses' => $responses],
            array_column(array_map(static fn (PeriodTotalDTO $total): array => ['key' => $total->key, 'count' => $total->count], $this->periodTotalsSource()->totals($this->year($year))), 'count', 'key'),
        );
    }
}
