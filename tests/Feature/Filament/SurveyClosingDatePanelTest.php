<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Filament;

use App\Application\Surveys\DTOs\SurveySubjectDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Surveys\Application\Factories\SubjectSnapshotFactory;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\CreateSurvey;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\EditSurvey;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\ViewSurvey;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * When a survey closes, chosen in the panel: a survey that lasts some days from when it goes out
 * shows those days until then, and its closing date afterwards (surveys#213).
 */
final class SurveyClosingDatePanelTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private SurveyRepositoryInterface $surveys;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        Notification::fake();
        ExampleThingSource::reset();
        $this->registerOnAdminPanel([SurveyResource::class]);
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
        $this->surveys = $this->app->make(SurveyRepositoryInterface::class);
        $this->actingAsPanelAdmin();
        $this->travelTo(new DateTimeImmutable('2030-01-04T10:00:00+00:00'));
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    public function test_a_survey_that_lasts_some_days_shows_them_until_it_goes_out(): void
    {
        $id = $this->lasting(7);

        Livewire::test(EditSurvey::class, ['record' => $id->value])
            ->assertFormFieldIsVisible('duration_days')
            ->assertFormSet(['duration_days' => 7])
            ->assertFormFieldIsHidden('closes_at');
        Livewire::test(ViewSurvey::class, ['record' => $id->value])
            ->assertFormFieldIsVisible('duration_days')
            ->assertFormFieldIsHidden('closes_at');
    }

    public function test_the_days_chosen_in_the_panel_are_the_ones_it_stays_open(): void
    {
        $id = $this->lasting(7);

        Livewire::test(EditSurvey::class, ['record' => $id->value])
            ->fillForm(['duration_days' => 21, 'reminder_hours_before' => 24])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->app->make(SurveyLifecycleService::class)->open($id);

        $survey = $this->surveys->findOrFail($id);
        $this->assertEquals(new DateTimeImmutable('2030-01-25T10:00:00+00:00'), $survey->closesAt());
        $this->assertSame(24, $survey->reminderHoursBefore());
    }

    #[TestWith([0])]
    #[TestWith([366])]
    #[TestWith(['1.5'])]
    public function test_the_days_are_between_one_and_a_year(int|string $days): void
    {
        $id = $this->lasting(7);

        Livewire::test(EditSurvey::class, ['record' => $id->value])
            ->fillForm(['duration_days' => $days])
            ->call('save')
            ->assertHasFormErrors(['duration_days']);

        $this->assertSame(7, $this->surveys->findOrFail($id)->durationDays());
    }

    public function test_without_days_the_closing_date_is_chosen_and_respected(): void
    {
        $id = $this->lasting(7);

        Livewire::test(EditSurvey::class, ['record' => $id->value])
            ->fillForm(['duration_days' => null])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertFormFieldIsHidden('duration_days')
            ->assertFormFieldIsVisible('closes_at')
            // Wall time in the display zone, an hour ahead of the storage one
            ->fillForm(['closes_at' => '2030-01-25 20:00:00'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->app->make(SurveyLifecycleService::class)->open($id);

        $this->assertEquals(new DateTimeImmutable('2030-01-25T19:00:00+00:00'), $this->surveys->findOrFail($id)->closesAt());
    }

    public function test_once_open_the_closing_date_is_chosen(): void
    {
        $id = $this->lasting(7);
        $this->app->make(SurveyLifecycleService::class)->open($id);

        Livewire::test(EditSurvey::class, ['record' => $id->value])
            ->assertFormFieldIsHidden('duration_days')
            ->assertFormFieldIsVisible('closes_at')
            ->fillForm(['closes_at' => '2030-01-25 20:00:00'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals(new DateTimeImmutable('2030-01-25T19:00:00+00:00'), $this->surveys->findOrFail($id)->closesAt());
    }

    public function test_saving_after_opening_on_the_same_page_keeps_the_closing_date(): void
    {
        $id = $this->lasting(7);

        Livewire::test(EditSurvey::class, ['record' => $id->value])
            ->callAction('open')
            ->fillForm(['title' => 'Otro título'])
            ->call('save')
            ->assertHasNoFormErrors();

        $survey = $this->surveys->findOrFail($id);
        $this->assertSame('Otro título', $survey->title());
        $this->assertEquals(new DateTimeImmutable('2030-01-11T10:00:00+00:00'), $survey->closesAt());
    }

    public function test_saving_a_page_shown_before_it_went_out_keeps_the_closing_date(): void
    {
        $id = $this->lasting(7);
        $page = Livewire::test(EditSurvey::class, ['record' => $id->value]);
        // Meanwhile it goes out by itself, or somebody else opens it
        $this->app->make(SurveyLifecycleService::class)->open($id);

        $page->fillForm(['title' => 'Otro título'])->call('save')->assertHasNoFormErrors();

        $survey = $this->surveys->findOrFail($id);
        $this->assertSame('Otro título', $survey->title());
        $this->assertEquals(new DateTimeImmutable('2030-01-11T10:00:00+00:00'), $survey->closesAt());
    }

    public function test_a_closing_date_typed_in_a_page_shown_before_it_went_out_is_kept(): void
    {
        $id = $this->lasting(7);
        $page = Livewire::test(EditSurvey::class, ['record' => $id->value]);
        $this->app->make(SurveyLifecycleService::class)->open($id);

        $page->fillForm(['closes_at' => '2030-01-25 20:00:00'])->call('save')->assertHasNoFormErrors();

        $this->assertEquals(new DateTimeImmutable('2030-01-25T19:00:00+00:00'), $this->surveys->findOrFail($id)->closesAt());
    }

    public function test_an_open_survey_can_be_left_without_a_closing_date(): void
    {
        $id = $this->lasting(7);
        $this->app->make(SurveyLifecycleService::class)->open($id);

        Livewire::test(EditSurvey::class, ['record' => $id->value])
            ->fillForm(['closes_at' => null])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($this->surveys->findOrFail($id)->closesAt());
    }

    public function test_a_general_survey_chooses_its_closing_date(): void
    {
        Livewire::test(CreateSurvey::class)
            ->assertFormFieldIsVisible('closes_at')
            ->assertFormFieldIsHidden('duration_days');

        $id = $this->store(null);

        Livewire::test(EditSurvey::class, ['record' => $id->value])
            ->assertFormFieldIsVisible('closes_at')
            ->assertFormFieldIsHidden('duration_days');
    }

    /**
     * A draft about a subject that stays open some days from when it goes out.
     */
    private function lasting(int $days): SurveyId
    {
        return $this->store($days);
    }

    private function store(?int $days): SurveyId
    {
        $thing = $days === null ? null : (new ExampleThingSource)->find('thing-1');

        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: 'Encuesta de ejemplo',
            description: null,
            definition: SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
            anonymous: false,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: $thing instanceof SurveySubjectDTO ? AudienceType::Subject : AudienceType::AllUsers,
            subject: $thing instanceof SurveySubjectDTO ? SubjectSnapshotFactory::fromDto($thing) : null,
            durationDays: $days,
        );
        $this->surveys->save($survey);

        return $survey->id();
    }
}
