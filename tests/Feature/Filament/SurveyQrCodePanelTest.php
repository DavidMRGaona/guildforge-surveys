<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Livewire\Livewire;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\PublicLinkMode;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Filament\Actions\SurveyActions;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\EditSurvey;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\ViewSurvey;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Código QR» in the survey's header: the address already shared, drawn to show and to download,
 * only while the survey takes responses.
 */
final class SurveyQrCodePanelTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private SurveyRepositoryInterface $surveys;

    private SurveyLifecycleService $lifecycle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([SurveyResource::class]);
        $this->surveys = $this->app->make(SurveyRepositoryInterface::class);
        $this->lifecycle = $this->app->make(SurveyLifecycleService::class);
    }

    public function test_an_open_survey_offers_its_code_on_the_edit_page(): void
    {
        $this->actingAsPanelAdmin();
        $survey = $this->survey(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->assertActionVisible('qr_code');
    }

    public function test_the_dialog_draws_the_public_link_and_says_who_answers_there(): void
    {
        $this->actingAsPanelAdmin();
        $survey = $this->survey(publicLink: true);
        $token = $this->lifecycle->open($survey->id(), notify: false)->publicToken;
        $this->assertIsString($token);

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->mountAction('qr_code')
            ->assertMountedActionModalSeeHtml('src="data:image/svg+xml;base64,')
            ->assertMountedActionModalSee(route('surveys.public', [$survey->id()->value, $token]))
            ->assertMountedActionModalSee(__('surveys::filament.qr_code.public_help'));
    }

    public function test_without_a_public_link_it_draws_the_signed_in_address(): void
    {
        $this->actingAsPanelAdmin();
        $survey = $this->survey(publicLink: false);
        $this->lifecycle->open($survey->id(), notify: false);

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->mountAction('qr_code')
            ->assertMountedActionModalSee(route('surveys.respond', $survey->id()->value))
            ->assertMountedActionModalSee(__('surveys::filament.qr_code.account_help'))
            ->assertMountedActionModalDontSee('/abierta/');
    }

    public function test_the_dialog_links_the_sheet_to_print(): void
    {
        $this->actingAsPanelAdmin();
        $survey = $this->survey(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->mountAction('qr_code')
            ->assertMountedActionModalSeeHtml('href="'.e(route('surveys.qr.print', [$survey->id()->value, 'a4'])).'"')
            ->assertMountedActionModalSee(__('surveys::filament.qr_code.print'));
    }

    public function test_it_downloads_a_png_at_the_size_chosen(): void
    {
        $this->actingAsPanelAdmin();
        $survey = $this->survey(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->callAction('qr_code', data: ['format' => 'png-512'])
            ->assertHasNoActionErrors()
            ->assertFileDownloaded('qr-encuesta-de-ejemplo-512.png', contentType: 'image/png');
    }

    public function test_it_downloads_an_svg(): void
    {
        $this->actingAsPanelAdmin();
        $survey = $this->survey(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->callAction('qr_code', data: ['format' => 'svg'])
            ->assertFileDownloaded('qr-encuesta-de-ejemplo.svg', contentType: 'image/svg+xml');
    }

    public function test_a_format_not_offered_is_refused(): void
    {
        $this->actingAsPanelAdmin();
        $survey = $this->survey(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->callAction('qr_code', data: ['format' => 'png-300'])
            ->assertHasActionErrors(['format']);
    }

    public function test_whoever_may_only_read_the_survey_gets_the_code_too(): void
    {
        $this->actingAs($this->userWith(['admin.access', 'surveys:surveys.moderate']));
        $survey = $this->survey(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);

        Livewire::test(ViewSurvey::class, ['record' => $survey->id()->value])
            ->assertActionVisible('qr_code')
            ->callAction('qr_code', data: ['format' => 'svg'])
            ->assertFileDownloaded('qr-encuesta-de-ejemplo.svg');
    }

    public function test_no_code_while_the_survey_takes_no_responses(): void
    {
        $this->actingAsPanelAdmin();
        $draft = $this->survey(publicLink: true);

        Livewire::test(EditSurvey::class, ['record' => $draft->id()->value])
            ->assertActionHidden('qr_code');

        $closed = $this->survey(publicLink: false);
        $this->lifecycle->open($closed->id(), notify: false);
        $this->lifecycle->close($closed->id());

        Livewire::test(EditSurvey::class, ['record' => $closed->id()->value])
            ->assertActionHidden('qr_code');
    }

    public function test_it_needs_to_see_the_survey(): void
    {
        $this->actingAs($this->userWith(['admin.access']));
        $survey = $this->survey(publicLink: true);
        $this->lifecycle->open($survey->id(), notify: false);

        $record = SurveyModel::query()->findOrFail($survey->id()->value);

        $this->assertFalse(SurveyActions::qrCode()->record($record)->isAuthorized());
    }

    private function survey(bool $publicLink): Survey
    {
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: 'Encuesta de ejemplo',
            description: null,
            definition: SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: AudienceType::AllUsers,
            publicLinkEnabled: $publicLink,
            closesAt: now()->addDays(7)->toDateTimeImmutable(),
            publicLinkMode: PublicLinkMode::Open,
        );
        $this->surveys->save($survey);

        return $survey;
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
