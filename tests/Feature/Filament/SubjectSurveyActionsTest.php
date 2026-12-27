<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Filament;

use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\Enums\SurveySubjectStatus;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\Surveys\Events\SurveySubjectEnded;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\EditSurvey;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\ListSurveys;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\ViewSurvey;
use Modules\Surveys\Notifications\SurveyInvitation;
use Modules\Surveys\Tests\Support\BuildsEndSurveys;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What the panel lets do with a subject's survey before it goes out, as the web lets its
 * organizers: choose how it goes out on the end, not send it and take it back (surveys#214).
 */
final class SubjectSurveyActionsTest extends ModuleTestCase
{
    use BuildsEndSurveys;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private UserModel $player;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        Notification::fake();
        ExampleThingSource::reset();
        $this->registerOnAdminPanel([SurveyResource::class]);
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
        $this->player = UserModel::factory()->create();
        ExampleThingSource::$audience = new SurveyAudienceDTO([$this->player->id]);
        $this->actingAsPanelAdmin();
        $this->travelTo(new DateTimeImmutable('2030-01-04T10:00:00+00:00'));
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    public function test_a_survey_sent_by_itself_some_hours_after_the_end_is_chosen_in_the_panel(): void
    {
        $survey = $this->endSurvey();

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->assertFormFieldIsVisible('send_on_end')
            ->assertFormFieldIsHidden('send_delay_hours')
            ->fillForm(['send_on_end' => true])
            ->assertFormFieldIsVisible('send_delay_hours')
            ->fillForm(['send_delay_hours' => 6])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->travelTo(new DateTimeImmutable('2030-01-05T20:10:00+00:00'));
        ExampleThingSource::$status = SurveySubjectStatus::Ended;
        event(new SurveySubjectEnded(ExampleThingSource::TYPE, 'thing-1', new DateTimeImmutable('2030-01-05T20:00:00+00:00')));

        $this->assertEquals(new DateTimeImmutable('2030-01-06T02:00:00+00:00'), $this->storedOf($survey)->scheduledSendAt());
    }

    public function test_turning_it_off_offers_the_survey_on_the_end(): void
    {
        $survey = $this->endSurvey(sendOnEnd: true, delay: 6);

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->assertFormSet(['send_on_end' => true, 'send_delay_hours' => 6])
            ->fillForm(['send_on_end' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($this->storedOf($survey)->sendsOnEnd());
    }

    #[TestWith([-1])]
    #[TestWith([8761])]
    #[TestWith([null])]
    public function test_the_hours_have_limits(?int $hours): void
    {
        $survey = $this->endSurvey(sendOnEnd: true, delay: 6);

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->fillForm(['send_delay_hours' => $hours])
            ->call('save')
            ->assertHasFormErrors(['send_delay_hours']);

        $this->assertSame(6, $this->storedOf($survey)->sendDelayHours());
    }

    public function test_only_a_survey_waiting_for_the_end_chooses_how_it_goes_out(): void
    {
        $own = $this->ownSurvey();
        Livewire::test(EditSurvey::class, ['record' => $own->id()->value])->assertFormFieldIsHidden('send_on_end');

        $ended = $this->endSurvey();
        $ended->markSubjectEnded(new DateTimeImmutable('2030-01-03T20:00:00+00:00'));
        $this->app->make(SurveyRepositoryInterface::class)->save($ended);
        Livewire::test(EditSurvey::class, ['record' => $ended->id()->value])
            ->assertFormFieldIsHidden('send_on_end')
            ->fillForm(['title' => 'Otro título'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Otro título', $this->storedOf($ended)->title());
    }

    public function test_opening_before_the_end_needs_the_second_confirmation(): void
    {
        $survey = $this->endSurvey();

        $page = Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])->mountAction('open');
        $component = $page->instance();
        $this->assertInstanceOf(EditSurvey::class, $component);
        $this->assertSame(__('surveys::filament.actions.open_before_end_description'), $component->getMountedAction()?->getModalDescription());
        $page->callMountedAction()->assertHasActionErrors(['confirmation']);
        $this->assertSame(SurveyStatus::Draft, $this->storedOf($survey)->status());
        Notification::assertNothingSent();

        $page->setActionData(['confirmation' => true])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(SurveyStatus::Open, $this->storedOf($survey)->status());
        Notification::assertSentTo($this->player, SurveyInvitation::class);
    }

    public function test_opening_from_the_list_before_the_end_needs_it_too(): void
    {
        $survey = $this->endSurvey();

        Livewire::test(ListSurveys::class)
            ->callAction(TestAction::make('open')->table($this->modelOf($survey)))
            ->assertHasActionErrors(['confirmation']);

        $this->assertSame(SurveyStatus::Draft, $this->storedOf($survey)->status());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_any_other_draft_opens_with_the_usual_confirmation(bool $ended): void
    {
        $survey = $ended ? $this->endSurvey() : $this->ownSurvey();
        if ($ended) {
            $survey->markSubjectEnded(new DateTimeImmutable('2030-01-03T20:00:00+00:00'));
            $this->app->make(SurveyRepositoryInterface::class)->save($survey);
        }

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->callAction('open')
            ->assertHasNoActionErrors();

        $this->assertSame(SurveyStatus::Open, $this->storedOf($survey)->status());
    }

    public function test_a_survey_is_not_sent_and_is_taken_back(): void
    {
        $survey = $this->endSurvey();

        $page = Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->assertActionHidden('take_back')
            ->callAction('dismiss')
            ->assertNotified(__('surveys::filament.actions.dismiss_done'));
        $this->assertNotNull($this->storedOf($survey)->dismissedAt());

        $page->assertActionHidden('dismiss')
            ->assertActionHidden('open')
            ->assertFormFieldIsHidden('send_on_end')
            ->callAction('take_back')
            ->assertNotified(__('surveys::filament.actions.take_back_done'));
        $this->assertNull($this->storedOf($survey)->dismissedAt());
        $page->assertActionVisible('open')->assertFormFieldIsVisible('send_on_end');
    }

    public function test_a_survey_is_not_sent_from_the_list(): void
    {
        $survey = $this->endSurvey();

        Livewire::test(ListSurveys::class)
            ->callAction(TestAction::make('dismiss')->table($this->modelOf($survey)))
            ->assertHasNoActionErrors();

        $this->assertNotNull($this->storedOf($survey)->dismissedAt());
    }

    public function test_the_survey_of_a_cancelled_subject_is_not_taken_back(): void
    {
        $survey = $this->endSurvey();
        $this->app->make(SurveyLifecycleService::class)->dismiss($survey->id());
        ExampleThingSource::$status = SurveySubjectStatus::Cancelled;

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->callAction('take_back')
            ->assertNotified(__('surveys::filament.actions.take_back_cancelled'));

        $this->assertNotNull($this->storedOf($survey)->dismissedAt());
    }

    public function test_a_survey_opened_meanwhile_is_not_dismissed(): void
    {
        $survey = $this->endSurvey();
        $page = Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])->mountAction('dismiss');
        $this->app->make(SurveyLifecycleService::class)->open($survey->id());

        $page->callMountedAction();

        $this->assertSame(SurveyStatus::Open, $this->storedOf($survey)->status());
        $this->assertNull($this->storedOf($survey)->dismissedAt());
    }

    public function test_only_a_subject_survey_nobody_received_is_dismissed(): void
    {
        $open = $this->ownSurvey();
        $this->app->make(SurveyLifecycleService::class)->open($open->id());

        Livewire::test(EditSurvey::class, ['record' => $open->id()->value])
            ->assertActionHidden('dismiss')
            ->assertActionHidden('take_back');
    }

    public function test_whoever_only_reads_neither_dismisses_nor_takes_back(): void
    {
        $survey = $this->endSurvey();
        $this->actingAs($this->userWith(['admin.access', 'surveys:surveys.moderate']));

        Livewire::test(ViewSurvey::class, ['record' => $survey->id()->value])
            ->assertActionHidden('dismiss')
            ->assertActionHidden('take_back');
    }

    /**
     * @param  list<string>  $permissionKeys
     */
    private function userWith(array $permissionKeys): UserModel
    {
        $role = RoleModel::query()->create(['name' => 'tester_'.uniqid(), 'display_name' => 'Permissions tester']);
        foreach ($permissionKeys as $key) {
            [$resource, $action, $module] = $key === 'admin.access' ? ['admin', 'access', null] : ['surveys', substr($key, strrpos($key, '.') + 1), 'surveys'];
            $permission = PermissionModel::query()->firstOrCreate(['key' => $key], ['label' => $key, 'resource' => $resource, 'action' => $action, 'module' => $module]);
            $role->permissions()->attach($permission->id);
        }

        $user = UserModel::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }
}
