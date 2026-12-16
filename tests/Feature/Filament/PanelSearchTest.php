<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Filament;

use DateTimeImmutable;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Resources\SurveyTemplateResource;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyTemplateModel;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Filament\AdminPanel;
use Tests\Support\Filament\AssertsGlobalSearchConvention;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The panel search (Cmd/Ctrl+K) finds surveys by title, with their status, and templates by
 * name (surveys#167), under the same permissions as their lists.
 */
final class PanelSearchTest extends ModuleTestCase
{
    use AssertsGlobalSearchConvention;
    use CreatesUsersWithPermissions;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([SurveyResource::class, SurveyTemplateResource::class]);
        $this->actingAsPanelAdmin();
    }

    public function test_every_resource_says_how_the_panel_search_finds_it(): void
    {
        $this->assertPanelResourcesDeclareGlobalSearch('Modules\\Surveys\\');
    }

    public function test_a_survey_is_found_by_its_title_with_its_status(): void
    {
        $this->survey('Jornadas de otoño', SurveyStatus::Open);
        $this->survey('Otra cosa', SurveyStatus::Draft);

        $result = $this->only($this->search('otoño'), SurveyResource::class);

        $this->assertSame('Jornadas de otoño', $this->title($result));
        $this->assertSame([
            __('surveys::filament.survey.fields.status') => __('surveys::filament.statuses.open'),
        ], $result->details);
    }

    public function test_a_template_is_found_by_its_name(): void
    {
        SurveyTemplateModel::query()->create(['name' => 'Valoración de jornadas', 'kind' => SurveyKind::Form->value, 'definition' => SurveyDefinitionTest::everyTypeDefinition()]);

        $result = $this->only($this->search('Valoración'), SurveyTemplateResource::class);

        $this->assertSame('Valoración de jornadas', $this->title($result));
    }

    public function test_whoever_may_only_view_results_opens_the_survey_view_page_and_finds_no_templates(): void
    {
        $this->actingAs($this->editorWithPermissions(['surveys:surveys.view_results']));
        $this->survey('Jornadas de otoño', SurveyStatus::Open);
        $survey = SurveyModel::query()->where('title', 'Jornadas de otoño')->firstOrFail();
        SurveyTemplateModel::query()->create(['name' => 'Jornadas tipo', 'kind' => SurveyKind::Form->value, 'definition' => SurveyDefinitionTest::everyTypeDefinition()]);

        $results = $this->search('Jornadas');

        $this->assertSame(
            SurveyResource::getUrl('view', ['record' => $survey]),
            $this->only($results, SurveyResource::class)->url,
        );
        $this->assertSame([], $this->titles($results, SurveyTemplateResource::class));
    }

    public function test_whoever_may_only_moderate_opens_the_survey_view_page(): void
    {
        $this->actingAs($this->editorWithPermissions(['surveys:surveys.moderate']));
        $this->survey('Jornadas de otoño', SurveyStatus::PendingReview);
        $survey = SurveyModel::query()->where('title', 'Jornadas de otoño')->firstOrFail();

        $result = $this->only($this->search('Jornadas'), SurveyResource::class);

        $this->assertSame(SurveyResource::getUrl('view', ['record' => $survey]), $result->url);
    }

    public function test_whoever_manages_surveys_opens_the_edit_page(): void
    {
        $this->actingAs($this->editorWithPermissions(['surveys:surveys.manage']));
        $this->survey('Jornadas de otoño', SurveyStatus::Draft);
        $survey = SurveyModel::query()->where('title', 'Jornadas de otoño')->firstOrFail();

        $result = $this->only($this->search('Jornadas'), SurveyResource::class);

        $this->assertSame(
            SurveyResource::getUrl('edit', ['record' => $survey]),
            $result->url,
        );
    }

    public function test_nobody_without_the_survey_permissions_finds_them(): void
    {
        $this->actingAs($this->editorWithPermissions(['events.view_any']));
        $this->survey('Jornadas de otoño', SurveyStatus::Open);
        SurveyTemplateModel::query()->create(['name' => 'Jornadas tipo', 'kind' => SurveyKind::Form->value, 'definition' => SurveyDefinitionTest::everyTypeDefinition()]);

        $results = $this->search('Jornadas');

        $this->assertSame([], $this->titles($results, SurveyResource::class));
        $this->assertSame([], $this->titles($results, SurveyTemplateResource::class));
    }

    private function survey(string $title, SurveyStatus $status): Survey
    {
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: $title,
            description: null,
            definition: SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: AudienceType::AllUsers,
            status: $status,
            closesAt: new DateTimeImmutable('2030-01-10T20:00:00+00:00'),
        );
        $this->app->make(SurveyRepositoryInterface::class)->save($survey);

        return $survey;
    }

    /**
     * @return array<string, list<GlobalSearchResult>>
     */
    private function search(string $query): array
    {
        $provider = AdminPanel::get()->getGlobalSearchProvider();
        $this->assertNotNull($provider);
        $results = $provider->getResults($query);
        $this->assertNotNull($results);

        $groups = [];

        foreach ($results->getCategories() as $group => $groupResults) {
            $groups[(string) $group] = array_values(array_filter(
                $groupResults instanceof Collection ? $groupResults->all() : (array) $groupResults,
                static fn (mixed $result): bool => $result instanceof GlobalSearchResult,
            ));
        }

        return $groups;
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<SurveyResource|SurveyTemplateResource>  $resource
     * @return list<GlobalSearchResult>
     */
    private function group(array $results, string $resource): array
    {
        return $results[mb_ucfirst($resource::getPluralModelLabel())] ?? [];
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<SurveyResource|SurveyTemplateResource>  $resource
     * @return list<string>
     */
    private function titles(array $results, string $resource): array
    {
        return array_map($this->title(...), $this->group($results, $resource));
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<SurveyResource|SurveyTemplateResource>  $resource
     */
    private function only(array $results, string $resource): GlobalSearchResult
    {
        $group = $this->group($results, $resource);
        $this->assertCount(1, $group);

        return $group[0];
    }

    private function title(GlobalSearchResult $result): string
    {
        return $result->title instanceof Htmlable ? $result->title->toHtml() : $result->title;
    }
}
