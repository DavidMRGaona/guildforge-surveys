<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Livewire\Livewire;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\EditSurvey;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\ViewSurvey;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Vista previa» in the header of the edit and read-only pages opens the survey as whoever
 * answers will see it, in a new tab, in any state.
 */
final class SurveyPreviewActionTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->registerOnAdminPanel([SurveyResource::class]);
        $this->travelTo(new DateTimeImmutable('2030-01-05T20:00:00+00:00'));
    }

    public function test_the_editor_opens_the_preview_in_a_new_tab(): void
    {
        $survey = $this->survey(open: false);
        $this->actingAs($this->userWith(['admin.access', 'surveys:surveys.manage']));

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->assertActionVisible('preview')
            ->assertActionHasUrl('preview', route('surveys.preview', $survey->id()->value))
            ->assertActionShouldOpenUrlInNewTab('preview');
    }

    public function test_an_open_survey_has_it_too_in_the_menu(): void
    {
        $survey = $this->survey(open: true);
        $this->actingAs($this->userWith(['admin.access', 'surveys:surveys.manage']));

        Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->assertActionHidden('preview')
            ->assertActionVisible('preview_more')
            ->assertActionHasUrl('preview_more', route('surveys.preview', $survey->id()->value))
            ->assertActionShouldOpenUrlInNewTab('preview_more');
    }

    public function test_the_read_only_page_has_it_for_moderation_and_results(): void
    {
        $survey = $this->survey(open: false);

        foreach (['surveys:surveys.moderate', 'surveys:surveys.view_results'] as $permission) {
            $this->actingAs($this->userWith(['admin.access', $permission]));

            Livewire::test(ViewSurvey::class, ['record' => $survey->id()->value])
                ->assertActionVisible('preview')
                ->assertActionHasUrl('preview', route('surveys.preview', $survey->id()->value));
        }
    }

    private function survey(bool $open): Survey
    {
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: 'Encuesta de ejemplo',
            description: null,
            definition: SurveyDefinition::fromArray(['sections' => [['id' => 's-1', 'questions' => [[
                'id' => 'q-1', 'type' => 'short_text', 'title' => '¿Algo que contar?', 'required' => false,
            ]]]]]),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: AudienceType::AllUsers,
            closesAt: new DateTimeImmutable('2030-01-10T20:00:00+00:00'),
        );
        if ($open) {
            $survey->open(new DateTimeImmutable('2030-01-01T10:00:00+00:00'));
        }
        $this->app->make(SurveyRepositoryInterface::class)->save($survey);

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
