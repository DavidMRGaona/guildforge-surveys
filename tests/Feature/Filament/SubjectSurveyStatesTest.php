<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Filament;

use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\CreateSurvey;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\EditSurvey;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\ListSurveys;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\ViewSurvey;
use Modules\Surveys\Filament\Support\SurveyStateHint;
use Modules\Surveys\Tests\Support\BuildsEndSurveys;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What the panel says about a subject's survey nobody has received yet: the same as the web says
 * to its organizers, instead of a bare «Borrador» (surveys#214).
 */
final class SubjectSurveyStatesTest extends ModuleTestCase
{
    use BuildsEndSurveys;
    use InteractsWithModulePanel;

    private const string ENDED = '2030-01-05T20:00:00+00:00';

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        Notification::fake();
        ExampleThingSource::reset();
        $this->registerOnAdminPanel([SurveyResource::class]);
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
        $this->actingAsPanelAdmin();
        $this->travelTo(new DateTimeImmutable('2030-01-04T10:00:00+00:00'));
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function states(): iterable
    {
        yield 'goes out by itself' => ['auto', 'Preparada: se enviará 6 h después de terminar'];
        yield 'goes out at once' => ['now', 'Preparada: se enviará en cuanto termine'];
        yield 'offered on the end' => ['offered', 'Preparada: al terminar se ofrecerá a quien la organiza'];
        yield 'scheduled' => ['scheduled', 'Programada: se enviará el 06/01/2030 03:00'];
        yield 'to send' => ['to_send', 'Pendiente de enviar: ya ha terminado'];
        yield 'rejected' => ['rejected', 'Rechazada: Falta una pregunta'];
        yield 'dismissed before the end' => ['dismissed', 'Descartada: no se enviará'];
        yield 'dismissed after the end' => ['dismissed_late', 'Descartada: no se enviará'];
        yield 'own draft dismissed' => ['own_dismissed', 'Descartada: no se enviará'];
    }

    #[DataProvider('states')]
    public function test_the_list_and_the_survey_page_say_its_state(string $state, string $text): void
    {
        $survey = $this->surveyIn($state);

        $this->assertSame($text, SurveyStateHint::for($this->modelOf($survey)));
        Livewire::test(ListSurveys::class)->assertSee($text);
        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])->assertSee($text);
        Livewire::test(ViewSurvey::class, ['record' => $survey->id()->value])->assertSee($text);
    }

    public function test_a_dismissed_survey_never_says_it_is_prepared(): void
    {
        $this->surveyIn('dismissed');

        Livewire::test(ListSurveys::class)->assertDontSee('Preparada');
    }

    #[DataProvider('plainStates')]
    public function test_the_other_states_need_no_explanation(string $state): void
    {
        $this->assertNull(SurveyStateHint::for($this->modelOf($this->surveyIn($state))));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function plainStates(): iterable
    {
        yield 'own draft' => ['own'];
        yield 'open' => ['open'];
        yield 'opened after dismissing it' => ['dismissed_open'];
    }

    public function test_the_list_shortens_a_long_reason_and_the_page_shows_it_whole(): void
    {
        $reason = str_repeat('Falta una pregunta. ', 20).'Final';
        $survey = $this->surveyIn('rejected', $reason);

        Livewire::test(ListSurveys::class)->assertDontSee('Final');
        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])->assertSeeText('Rechazada: '.$reason);
    }

    public function test_a_reason_is_text_never_html(): void
    {
        $survey = $this->surveyIn('rejected', '<b>negrita</b>');

        Livewire::test(ListSurveys::class)->assertDontSeeHtml('<b>negrita</b>');
        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])->assertDontSeeHtml('<b>negrita</b>');
    }

    public function test_the_page_says_what_the_survey_is_about(): void
    {
        $survey = $this->endSurvey();

        foreach ([EditSurvey::class, ViewSurvey::class] as $page) {
            Livewire::test($page, ['record' => $survey->id()->value])
                ->assertSchemaComponentVisible('about')
                ->assertSeeText('Partida de ejemplo (Cosa de ejemplo)');
        }
    }

    public function test_a_new_survey_has_neither_state_nor_subject(): void
    {
        Livewire::test(CreateSurvey::class)
            ->assertSchemaComponentHidden('state')
            ->assertSchemaComponentHidden('about');
    }

    private function surveyIn(string $state, string $reason = 'Falta una pregunta'): Survey
    {
        $now = new DateTimeImmutable('2030-01-04T10:00:00+00:00');
        $ended = new DateTimeImmutable(self::ENDED);
        $survey = match ($state) {
            'auto' => $this->endSurvey(sendOnEnd: true, delay: 6),
            'now' => $this->endSurvey(sendOnEnd: true),
            'own', 'own_dismissed' => $this->ownSurvey(),
            default => $this->endSurvey(),
        };

        if (in_array($state, ['scheduled', 'to_send', 'rejected', 'dismissed_late'], true)) {
            $survey->markSubjectEnded($ended);
        }

        if (in_array($state, ['dismissed', 'own_dismissed', 'dismissed_late', 'dismissed_open'], true)) {
            $survey->dismiss($now);
        }

        if ($state === 'scheduled') {
            $survey->scheduleSending($ended->modify('+6 hours'));
        }

        if ($state === 'rejected') {
            $survey->submitForReview((string) Str::uuid7(), $now);
            $survey->reject((string) Str::uuid7(), $reason, $now);
        }

        if (in_array($state, ['open', 'dismissed_open'], true)) {
            $survey->open($now);
        }

        $this->app->make(SurveyRepositoryInterface::class)->save($survey);

        return $survey;
    }
}
