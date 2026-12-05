<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Application;

use App\Application\Surveys\DTOs\EndSurveySelection;
use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\Enums\SurveySubjectStatus;
use App\Application\Surveys\Enums\SurveySurface;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\Surveys\Events\SurveySubjectEnded;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Modules\Surveys\Application\DTOs\OrganizerSurveyInput;
use Modules\Surveys\Application\Services\OrganizerSurveyService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Entities\SurveyTemplate;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Domain\Repositories\PendingSubjectEndRepositoryInterface;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\Repositories\SurveyTemplateRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Domain\ValueObjects\SurveyTemplateId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\PendingSubjectEndModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Services\SubjectEndSurveyChoice;
use Modules\Surveys\Listeners\OfferSurveyWhenSubjectEnds;
use Modules\Surveys\Listeners\RememberPendingSubjectEnd;
use Modules\Surveys\Notifications\SurveyScheduled;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The subject's module already says it ended, but the queued end notice has not reached the
 * surveys module yet: until it does, the subject counts as not ended for its survey, so what
 * its organizers prepare or choose meanwhile goes out as its type says, timed from the end.
 */
final class EndSurveyBeforeEndNoticeTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private UserModel $organizer;

    private SurveyTemplate $template;

    private DateTimeImmutable $endedAt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        Notification::fake();
        ExampleThingSource::reset();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);

        $this->organizer = UserModel::factory()->create();
        $players = UserModel::factory()->count(2)->create();
        ExampleThingSource::$audience = new SurveyAudienceDTO(array_values($players->map(static fn (UserModel $player): string => $player->id)->all()));
        ExampleThingSource::$organizerIds = [$this->organizer->id];
        ExampleThingSource::$managers = [$this->organizer->id];

        $this->template = new SurveyTemplate(
            SurveyTemplateId::generate(),
            'Valoración de ejemplo',
            'Cuéntanos qué tal fue',
            SurveyKind::Form,
            SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
        );
        $this->app->make(SurveyTemplateRepositoryInterface::class)->save($this->template);
        config()->set('modules.settings.surveys.subject_types', [
            ExampleThingSource::TYPE => ['template_id' => $this->template->id()->value, 'auto_send' => true, 'send_delay_hours' => 12],
        ]);

        // Ended at 20:00 by its module, which announced it; its notice is still in the queue
        $this->endedAt = new DateTimeImmutable('2030-01-05T20:00:00+00:00');
        $this->travelTo($this->endedAt);
        ExampleThingSource::$status = SurveySubjectStatus::Ended;
        $this->app->make(RememberPendingSubjectEnd::class)->handle($this->endEvent());

        // The organizer acts a minute later
        $this->travelTo($this->endedAt->modify('+1 minute'));
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    public function test_a_survey_prepared_before_the_end_notice_goes_out_as_its_type_says(): void
    {
        $this->app->make(OrganizerSurveyService::class)->prepare(ExampleThingSource::TYPE, 'thing-1', $this->organizer->id);

        $this->processEndNotice();

        $survey = $this->onlySurvey();
        $this->assertSame(SurveyStatus::Draft, $survey->status());
        $this->assertEquals($this->endedAt, $survey->subjectEndedAt());
        $this->assertEquals($this->endedAt->modify('+12 hours'), $survey->scheduledSendAt());
        Notification::assertSentTo($this->organizer, SurveyScheduled::class);
    }

    public function test_a_survey_prepared_before_the_end_notice_past_its_delay_opens_at_once(): void
    {
        $this->travelTo($this->endedAt->modify('+13 hours'));
        $this->app->make(OrganizerSurveyService::class)->prepare(ExampleThingSource::TYPE, 'thing-1', $this->organizer->id);

        $this->processEndNotice();

        $this->assertSame(SurveyStatus::Open, $this->onlySurvey()->status());
    }

    public function test_a_template_chosen_before_the_end_notice_goes_out_as_its_type_says(): void
    {
        $this->choose('type-default');

        // Prepared at once, as after the end, so it can be edited (the web's «Preparar encuesta»)
        $prepared = $this->onlySurvey();
        $this->assertTrue($prepared->isAwaitingSubjectEnd());
        $choice = $this->app->make(SubjectEndSurveyChoice::class)->forForm(ExampleThingSource::TYPE, 'thing-1', $this->organizer->id, SurveySurface::Web);
        $this->assertSame(route('surveys.manage.edit', $prepared->id()->value), $choice?->editUrl);

        $this->processEndNotice();

        $survey = $this->onlySurvey();
        $this->assertSame($this->template->id()->value, $survey->templateId()?->value);
        $this->assertEquals($this->endedAt->modify('+12 hours'), $survey->scheduledSendAt());
    }

    public function test_a_survey_of_its_own_chosen_before_the_end_notice_goes_out_as_its_type_says(): void
    {
        $this->choose('own', 'template:'.$this->template->id()->value);

        $this->processEndNotice();

        $this->assertEquals($this->endedAt->modify('+12 hours'), $this->onlySurvey()->scheduledSendAt());
    }

    public function test_a_draft_chosen_before_the_end_notice_goes_out_as_its_type_says(): void
    {
        $draft = $this->app->make(OrganizerSurveyService::class)->create(ExampleThingSource::TYPE, 'thing-1', $this->organizer->id, SurveyKind::Form, $this->ownInput());
        $this->choose('draft:'.$draft->id()->value);
        $this->assertTrue($this->onlySurvey()->isAwaitingSubjectEnd());

        $this->processEndNotice();

        $survey = $this->onlySurvey();
        $this->assertSame($draft->id()->value, $survey->id()->value);
        $this->assertEquals($this->endedAt->modify('+12 hours'), $survey->scheduledSendAt());
    }

    public function test_none_chosen_before_the_end_notice_sends_nothing(): void
    {
        $this->choose('none');

        $this->processEndNotice();

        $this->assertSame(0, SurveyModel::query()->count());
    }

    public function test_the_field_says_what_the_end_will_send_before_the_end_notice(): void
    {
        $choice = $this->app->make(SubjectEndSurveyChoice::class)->forForm(ExampleThingSource::TYPE, 'thing-1', $this->organizer->id, SurveySurface::Panel);

        $this->assertNotNull($choice);
        $this->assertSame('type-default', $choice->selected);
    }

    public function test_the_end_notice_clears_the_pending_end(): void
    {
        $this->processEndNotice();

        $this->assertFalse($this->app->make(PendingSubjectEndRepositoryInterface::class)->isPending(ExampleThingSource::TYPE, 'thing-1', now()->toDateTimeImmutable()));
        $choice = $this->app->make(SubjectEndSurveyChoice::class)->forForm(ExampleThingSource::TYPE, 'thing-1', $this->organizer->id, SurveySurface::Panel);
        $this->assertSame('survey:'.$this->onlySurvey()->id()->value, $choice?->selected);
    }

    public function test_announcing_the_end_marks_it_pending_until_its_notice_is_handled(): void
    {
        $pending = $this->app->make(PendingSubjectEndRepositoryInterface::class);
        $pending->forget(ExampleThingSource::TYPE, 'thing-1');

        // Both listeners run here, the queued one synchronously
        event($this->endEvent());

        $this->assertFalse($pending->isPending(ExampleThingSource::TYPE, 'thing-1', now()->toDateTimeImmutable()));
        $this->assertSame(1, SurveyModel::query()->count());
    }

    public function test_announcing_the_end_marks_it_pending_before_its_notice_is_queued(): void
    {
        Queue::fake();
        $pending = $this->app->make(PendingSubjectEndRepositoryInterface::class);
        $pending->forget(ExampleThingSource::TYPE, 'thing-1');

        event($this->endEvent());

        $this->assertTrue($pending->isPending(ExampleThingSource::TYPE, 'thing-1', now()->toDateTimeImmutable()));
        Queue::assertPushed(CallQueuedListener::class, static fn (CallQueuedListener $job): bool => $job->class === OfferSurveyWhenSubjectEnds::class);
        Queue::assertNotPushed(CallQueuedListener::class, static fn (CallQueuedListener $job): bool => $job->class === RememberPendingSubjectEnd::class);
    }

    public function test_a_pending_end_counts_until_a_day_has_gone_by(): void
    {
        $pending = $this->app->make(PendingSubjectEndRepositoryInterface::class);

        $this->assertTrue($pending->isPending(ExampleThingSource::TYPE, 'thing-1', $this->endedAt->modify('+24 hours -1 second')));
        $this->assertFalse($pending->isPending(ExampleThingSource::TYPE, 'thing-1', $this->endedAt->modify('+24 hours')));
    }

    public function test_marking_another_end_drops_the_marks_whose_notice_never_came(): void
    {
        $pending = $this->app->make(PendingSubjectEndRepositoryInterface::class);

        $pending->remember(ExampleThingSource::TYPE, 'thing-3', $this->endedAt->modify('+25 hours'));

        $this->assertSame(1, PendingSubjectEndModel::query()->count());
        $this->assertSame('thing-3', PendingSubjectEndModel::query()->value('subject_id'));
    }

    public function test_a_pending_end_no_longer_counts_after_a_day(): void
    {
        // The notice never came (its job failed for good): the subject ended, as before
        $this->travelTo($this->endedAt->modify('+24 hours +1 minute'));

        $survey = $this->app->make(OrganizerSurveyService::class)->prepare(ExampleThingSource::TYPE, 'thing-1', $this->organizer->id);

        $this->assertFalse($survey->isAwaitingSubjectEnd());
        $this->assertNull($survey->scheduledSendAt());
        $choice = $this->app->make(SubjectEndSurveyChoice::class)->forForm(ExampleThingSource::TYPE, 'thing-1', $this->organizer->id, SurveySurface::Panel);
        $this->assertSame('survey:'.$survey->id()->value, $choice?->selected);
    }

    public function test_a_subject_ended_without_a_pending_end_is_prepared_ready_to_send(): void
    {
        $this->app->make(PendingSubjectEndRepositoryInterface::class)->forget(ExampleThingSource::TYPE, 'thing-1');

        $survey = $this->app->make(OrganizerSurveyService::class)->prepare(ExampleThingSource::TYPE, 'thing-1', $this->organizer->id);

        $this->assertFalse($survey->isAwaitingSubjectEnd());
        $this->assertNull($survey->scheduledSendAt());
    }

    public function test_a_survey_prepared_while_the_end_notice_is_handled_still_waits_for_it(): void
    {
        // None goes out on the end, so its notice makes nothing; right as it finishes, before
        // the mark is gone, the organizer chooses a template after all
        $this->choose('none');
        $real = $this->app->make(PendingSubjectEndRepositoryInterface::class);
        $this->app->instance(PendingSubjectEndRepositoryInterface::class, new readonly class($real, fn () => $this->choose('type-default')) implements PendingSubjectEndRepositoryInterface
        {
            public function __construct(private PendingSubjectEndRepositoryInterface $real, private \Closure $meanwhile) {}

            public function remember(string $sourceType, string $subjectId, DateTimeImmutable $now): void
            {
                $this->real->remember($sourceType, $subjectId, $now);
            }

            public function forget(string $sourceType, string $subjectId): void
            {
                ($this->meanwhile)();
                $this->real->forget($sourceType, $subjectId);
            }

            public function isPending(string $sourceType, string $subjectId, DateTimeImmutable $now): bool
            {
                return $this->real->isPending($sourceType, $subjectId, $now);
            }
        });

        $this->processEndNotice();

        $survey = $this->onlySurvey();
        $this->assertFalse($survey->isAwaitingSubjectEnd());
        $this->assertEquals($this->endedAt->modify('+12 hours'), $survey->scheduledSendAt());
    }

    public function test_failing_to_mark_the_end_pending_never_stops_the_module_that_ended_it(): void
    {
        $this->app->instance(PendingSubjectEndRepositoryInterface::class, new class implements PendingSubjectEndRepositoryInterface
        {
            public function remember(string $sourceType, string $subjectId, DateTimeImmutable $now): void
            {
                throw new RuntimeException('Database unavailable');
            }

            public function forget(string $sourceType, string $subjectId): void {}

            public function isPending(string $sourceType, string $subjectId, DateTimeImmutable $now): bool
            {
                return false;
            }
        });

        $log = Log::spy();

        event($this->endEvent());

        $this->assertSame(1, SurveyModel::query()->count());
        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => str_contains($message, 'pending')
            && $context === ['source_type' => ExampleThingSource::TYPE, 'subject_id' => 'thing-1', 'exception' => RuntimeException::class]);
    }

    private function endEvent(): SurveySubjectEnded
    {
        return new SurveySubjectEnded(ExampleThingSource::TYPE, 'thing-1', $this->endedAt);
    }

    private function processEndNotice(): void
    {
        $this->app->make(OfferSurveyWhenSubjectEnds::class)->handle($this->endEvent());
    }

    private function choose(string $value, ?string $base = null): void
    {
        $this->app->make(SubjectEndSurveyChoice::class)->choose(ExampleThingSource::TYPE, 'thing-1', new EndSurveySelection($value, $base), $this->organizer->id);
    }

    private function onlySurvey(): Survey
    {
        $this->assertSame(1, SurveyModel::query()->count());
        $id = SurveyModel::query()->value('id');

        return $this->app->make(SurveyRepositoryInterface::class)->findOrFail(SurveyId::fromString((string) $id));
    }

    private function ownInput(): OrganizerSurveyInput
    {
        return new OrganizerSurveyInput(
            title: 'Qué jugar después',
            description: null,
            definition: SurveyDefinition::fromArray(['sections' => [[
                'id' => 'section-1',
                'title' => null,
                'description' => null,
                'questions' => [[
                    'id' => 'question-1',
                    'key' => null,
                    'type' => 'short_text',
                    'title' => '¿Qué te gustaría jugar?',
                    'help' => null,
                    'required' => true,
                ]],
            ]]]),
            anonymous: false,
            durationDays: 3,
            closesAt: null,
            reminderHoursBefore: null,
            liveResults: false,
            visibleToRespondents: true,
        );
    }
}
