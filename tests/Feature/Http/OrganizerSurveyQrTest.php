<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Http;

use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Entities\SurveyTemplate;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyTemplateRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Domain\ValueObjects\SurveyTemplateId;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Mostrar QR» on the subject's page: the address the organizer already copies, drawn for whoever
 * manages the subject now and only while the survey is open.
 */
final class OrganizerSurveyQrTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private UserModel $organizer;

    private SurveyLifecycleService $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        Notification::fake();
        ExampleThingSource::reset();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);

        $this->organizer = UserModel::factory()->create();
        ExampleThingSource::$organizerIds = [$this->organizer->id];
        ExampleThingSource::$managers = [$this->organizer->id];
        ExampleThingSource::$audience = new SurveyAudienceDTO([UserModel::factory()->create()->id]);
        $this->lifecycle = $this->app->make(SurveyLifecycleService::class);
        $this->travelTo(new DateTimeImmutable('2030-01-05T20:00:00+00:00'));
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    public function test_the_organizer_gets_the_code_as_svg(): void
    {
        $survey = $this->openSurvey();

        $response = $this->actingAs($this->organizer)->get(route('surveys.manage.qr', $survey->id()->value));

        $response->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('<svg', (string) $response->getContent());
    }

    public function test_the_organizer_downloads_it_as_png(): void
    {
        $survey = $this->openSurvey();

        $response = $this->actingAs($this->organizer)->get(route('surveys.manage.qr', [$survey->id()->value, 'formato' => 'png']));

        $response->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertDownload('qr-valoracion-de-ejemplo-1024.png');
        $this->assertStringStartsWith("\x89PNG", (string) $response->getContent());
    }

    public function test_an_unknown_format_is_not_found(): void
    {
        $survey = $this->openSurvey();

        $this->actingAs($this->organizer)
            ->get(route('surveys.manage.qr', [$survey->id()->value, 'formato' => 'gif']))
            ->assertNotFound();
    }

    public function test_strangers_and_lost_managers_are_refused(): void
    {
        $survey = $this->openSurvey();

        $this->actingAs(UserModel::factory()->create())
            ->get(route('surveys.manage.qr', $survey->id()->value))
            ->assertForbidden();

        ExampleThingSource::$managers = [];
        $this->actingAs($this->organizer)
            ->get(route('surveys.manage.qr', $survey->id()->value))
            ->assertForbidden();
    }

    public function test_a_survey_not_open_or_unknown_has_no_code(): void
    {
        $draft = $this->survey();
        $this->actingAs($this->organizer)->get(route('surveys.manage.qr', $draft->id()->value))->assertNotFound();

        $closed = $this->openSurvey();
        $this->lifecycle->close($closed->id());
        $this->actingAs($this->organizer)->get(route('surveys.manage.qr', $closed->id()->value))->assertNotFound();

        $this->actingAs($this->organizer)->get(route('surveys.manage.qr', SurveyId::generate()->value))->assertNotFound();
    }

    public function test_guests_are_sent_to_sign_in(): void
    {
        $survey = $this->openSurvey();

        $this->get(route('surveys.manage.qr', $survey->id()->value))->assertRedirect();
    }

    public function test_the_subject_page_offers_the_code_of_open_surveys_only(): void
    {
        $draft = $this->survey();
        $this->travel(1)->minutes();
        $open = $this->openSurvey();

        $this->actingAs($this->organizer)->get(route('surveys.subject', [ExampleThingSource::TYPE, 'thing-1']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('surveys', 2)
                ->where('surveys.0.id', $open->id()->value)
                ->where('surveys.0.qrUrl', route('surveys.manage.qr', $open->id()->value))
                ->where('surveys.1.id', $draft->id()->value)
                ->where('surveys.1.qrUrl', null));
    }

    private function openSurvey(): Survey
    {
        $survey = $this->survey();
        $this->lifecycle->open($survey->id(), notify: false);

        return $survey;
    }

    private function survey(): Survey
    {
        $template = new SurveyTemplate(
            SurveyTemplateId::generate(),
            'Valoración de ejemplo',
            null,
            SurveyKind::Form,
            SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
        );
        $this->app->make(SurveyTemplateRepositoryInterface::class)->save($template);

        return $this->lifecycle->createFromTemplateForSubject(ExampleThingSource::TYPE, 'thing-1', $template, anonymous: true, durationDays: 7, subjectEndKey: null);
    }
}
