<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Http;

use App\Application\Services\TimezoneServiceInterface;
use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Entities\SurveyTemplate;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\PublicLinkMode;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\Repositories\SurveyTemplateRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Domain\ValueObjects\SurveyTemplateId;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The sheet that prints a survey's QR code (surveys#178): one A4, or four A6 on an A4 to cut.
 * From the panel it carries the address the panel shares; from the organizer's page, the one
 * they copy. Each route keeps its own check.
 */
final class SurveyQrPrintTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private SurveyRepositoryInterface $surveys;

    private SurveyLifecycleService $lifecycle;

    private UserModel $organizer;

    private DateTimeImmutable $closesAt;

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
        $this->travelTo(new DateTimeImmutable('2030-01-05T20:00:00+00:00'));
        $this->closesAt = new DateTimeImmutable('2030-01-12T20:00:00+00:00');

        $this->surveys = $this->app->make(SurveyRepositoryInterface::class);
        $this->lifecycle = $this->app->make(SurveyLifecycleService::class);
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    public function test_the_panel_prints_an_a4_sheet_with_the_public_link(): void
    {
        $survey = $this->general(publicLink: true);
        $token = $this->lifecycle->open($survey->id(), notify: false)->publicToken;
        $this->assertIsString($token);

        $response = $this->actingAs($this->panelViewer())->get(route('surveys.qr.print', [$survey->id()->value, 'a4']));

        $this->assertPrintable($response);
        $response->assertSee('Encuesta de las jornadas')
            ->assertSee(__('surveys::messages.qr_print.scan'))
            ->assertSee(__('surveys::messages.qr_print.closes_at', ['date' => $this->app->make(TimezoneServiceInterface::class)->format($this->closesAt)]))
            ->assertSee($this->short(route('surveys.public', [$survey->id()->value, $token])));
        $this->assertSame(1, substr_count((string) $response->getContent(), 'src="data:image/svg+xml;base64,'));
    }

    public function test_without_a_public_link_the_panel_sheet_carries_the_signed_in_address(): void
    {
        $survey = $this->general(publicLink: false);
        $this->lifecycle->open($survey->id(), notify: false);

        $this->actingAs($this->panelViewer())->get(route('surveys.qr.print', [$survey->id()->value, 'a4']))
            ->assertOk()
            ->assertSee($this->short(route('surveys.respond', $survey->id()->value)))
            ->assertDontSee('/abierta/');
    }

    public function test_the_a6_sheet_puts_four_copies_on_an_a4_to_cut(): void
    {
        $survey = $this->general(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);

        $response = $this->actingAs($this->panelViewer())->get(route('surveys.qr.print', [$survey->id()->value, 'a6']));

        $this->assertPrintable($response);
        $this->assertSame(4, substr_count((string) $response->getContent(), 'src="data:image/svg+xml;base64,'));
        $response->assertSee('size: A4 portrait', false)
            ->assertSee(__('surveys::messages.qr_print.cut_help'));
    }

    public function test_the_toolbar_switches_paper_on_the_same_route(): void
    {
        $survey = $this->general(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);

        $this->actingAs($this->panelViewer())->get(route('surveys.qr.print', [$survey->id()->value, 'a4']))
            ->assertSee(route('surveys.qr.print', [$survey->id()->value, 'a6']), false)
            ->assertSee('aria-current="page"', false);
    }

    public function test_the_panel_sheet_needs_to_see_the_survey(): void
    {
        $survey = $this->general(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);
        $url = route('surveys.qr.print', [$survey->id()->value, 'a4']);

        $this->actingAs($this->userWith(['admin.access']))->get($url)->assertForbidden();
        // Managing the subject is the web's check, not the panel's
        $this->actingAs($this->organizer)->get($url)->assertForbidden();
        auth()->logout();
        $this->get($url)->assertRedirect();
    }

    public function test_no_sheet_while_the_survey_takes_no_responses_or_for_an_unknown_paper(): void
    {
        $viewer = $this->panelViewer();
        $draft = $this->general(publicLink: true);
        $this->actingAs($viewer)->get(route('surveys.qr.print', [$draft->id()->value, 'a4']))->assertNotFound();

        $closed = $this->general(publicLink: true);
        $this->lifecycle->open($closed->id(), notify: false);
        $this->lifecycle->close($closed->id());
        $this->actingAs($viewer)->get(route('surveys.qr.print', [$closed->id()->value, 'a4']))->assertNotFound();

        $this->actingAs($viewer)->get(route('surveys.qr.print', [SurveyId::generate()->value, 'a4']))->assertNotFound();
        $this->actingAs($viewer)->get('/encuestas/'.$draft->id()->value.'/codigo-qr/a5')->assertNotFound();
    }

    public function test_the_organizer_prints_the_address_they_copy(): void
    {
        $survey = $this->subjectSurvey();
        $survey->changeAudience(AudienceType::Subject, [], true, false, PublicLinkMode::Open);
        $this->surveys->save($survey);
        $this->lifecycle->open($survey->id(), notify: false);

        $response = $this->actingAs($this->organizer)->get(route('surveys.manage.qr.print', [$survey->id()->value, 'a6']));

        $this->assertPrintable($response);
        $response->assertSee($this->short(route('surveys.respond', $survey->id()->value)))
            ->assertDontSee('/abierta/')
            ->assertSee(route('surveys.manage.qr.print', [$survey->id()->value, 'a4']), false);
    }

    public function test_strangers_and_lost_managers_cannot_print_the_organizer_sheet(): void
    {
        $survey = $this->subjectSurvey();
        $this->lifecycle->open($survey->id(), notify: false);
        $url = route('surveys.manage.qr.print', [$survey->id()->value, 'a4']);

        $this->actingAs(UserModel::factory()->create())->get($url)->assertForbidden();

        ExampleThingSource::$managers = [];
        $this->actingAs($this->organizer)->get($url)->assertForbidden();
    }

    public function test_the_organizer_gets_no_sheet_while_the_survey_is_not_open(): void
    {
        $survey = $this->subjectSurvey();

        $this->actingAs($this->organizer)->get(route('surveys.manage.qr.print', [$survey->id()->value, 'a4']))->assertNotFound();
        $this->actingAs($this->organizer)->get(route('surveys.manage.qr.print', [SurveyId::generate()->value, 'a4']))->assertNotFound();
    }

    public function test_the_subject_page_links_the_sheet_of_open_surveys_only(): void
    {
        $draft = $this->subjectSurvey();
        $this->travel(1)->minutes();
        $open = $this->subjectSurvey();
        $this->lifecycle->open($open->id(), notify: false);

        $this->actingAs($this->organizer)->get(route('surveys.subject', [ExampleThingSource::TYPE, 'thing-1']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('surveys.0.id', $open->id()->value)
                ->where('surveys.0.qrPrintUrl', route('surveys.manage.qr.print', [$open->id()->value, 'a4']))
                ->where('surveys.1.id', $draft->id()->value)
                ->where('surveys.1.qrPrintUrl', null));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertPrintable(TestResponse $response): void
    {
        $response->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee(__('surveys::messages.qr_print.print'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * The address as printed: without the scheme, so it is shorter to type.
     */
    private function short(string $url): string
    {
        return (string) preg_replace('#^https?://#', '', $url);
    }

    private function general(bool $publicLink): Survey
    {
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: 'Encuesta de las jornadas',
            description: null,
            definition: SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: AudienceType::AllUsers,
            publicLinkEnabled: $publicLink,
            closesAt: $this->closesAt,
            publicLinkMode: PublicLinkMode::Open,
        );
        $this->surveys->save($survey);

        return $survey;
    }

    private function subjectSurvey(): Survey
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

    private function panelViewer(): UserModel
    {
        return $this->userWith(['admin.access', 'surveys:surveys.moderate']);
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
