<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\Page;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\EditSurvey;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\ViewSurvey;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The survey's header shows at most three actions, one of them highlighted, and puts the rest in
 * the «⋯» menu (surveys#162). A list in the expected layouts is the menu, in its order.
 */
final class SurveyHeaderActionsTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    private const array EVERYTHING = [
        'admin.access',
        'surveys:surveys.manage',
        'surveys:surveys.moderate',
        'surveys:surveys.view_results',
    ];

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        $this->registerOnAdminPanel([SurveyResource::class]);
        $this->travelTo(new DateTimeImmutable('2030-01-05T20:00:00+00:00'));
    }

    /**
     * The public link can only be renewed while the survey takes responses.
     *
     * @return iterable<string, array{SurveyStatus, list<string|list<string>>, string}>
     */
    public static function editLayouts(): iterable
    {
        yield 'draft' => [SurveyStatus::Draft, ['preview', 'open', ['duplicate', 'save_as_template', 'delete']], 'open'];
        yield 'pending review' => [SurveyStatus::PendingReview, ['preview', 'approve', 'reject', ['results_more', 'duplicate', 'save_as_template', 'delete']], 'approve'];
        yield 'open' => [SurveyStatus::Open, ['results', 'close', ['preview_more', 'qr_code', 'renew_public_link', 'duplicate', 'save_as_template', 'delete']], 'results'];
        yield 'closed' => [SurveyStatus::Closed, ['results', ['preview_more', 'duplicate', 'save_as_template', 'delete']], 'results'];
    }

    /**
     * @param  list<string|list<string>>  $layout
     */
    #[DataProvider('editLayouts')]
    public function test_the_edit_page_highlights_one_action_per_state(SurveyStatus $status, array $layout, string $highlighted): void
    {
        $survey = $this->surveyIn($status);
        $this->actingAs($this->userWith(self::EVERYTHING));

        $page = Livewire::test(EditSurvey::class, ['record' => $survey->id()->value]);

        $this->assertSame($layout, $this->layout($page));
        $this->assertSame([$highlighted], $this->highlighted($page));
    }

    /**
     * @return iterable<string, array{SurveyStatus, list<string|list<string>>, string}>
     */
    public static function viewLayouts(): iterable
    {
        yield 'draft' => [SurveyStatus::Draft, ['preview', 'edit', ['duplicate', 'save_as_template']], 'edit'];
        yield 'pending review' => [SurveyStatus::PendingReview, ['preview', 'approve', 'reject', ['results_more', 'edit_more', 'duplicate', 'save_as_template']], 'approve'];
        yield 'open' => [SurveyStatus::Open, ['results', 'edit', ['preview_more', 'qr_code', 'renew_public_link', 'duplicate', 'save_as_template']], 'edit'];
        yield 'closed' => [SurveyStatus::Closed, ['results', 'edit', ['preview_more', 'duplicate', 'save_as_template']], 'edit'];
    }

    /**
     * @param  list<string|list<string>>  $layout
     */
    #[DataProvider('viewLayouts')]
    public function test_the_read_only_page_highlights_editing_when_it_can(SurveyStatus $status, array $layout, string $highlighted): void
    {
        $survey = $this->surveyIn($status);
        $this->actingAs($this->userWith(self::EVERYTHING));

        $page = Livewire::test(ViewSurvey::class, ['record' => $survey->id()->value]);

        $this->assertSame($layout, $this->layout($page));
        $this->assertSame([$highlighted], $this->highlighted($page));
    }

    /**
     * @return iterable<string, array{class-string<EditSurvey|ViewSurvey>, SurveyStatus}>
     */
    public static function pagesAndStatuses(): iterable
    {
        foreach ([EditSurvey::class, ViewSurvey::class] as $page) {
            foreach (SurveyStatus::cases() as $status) {
                yield class_basename($page).' '.$status->value => [$page, $status];
            }
        }
    }

    /**
     * At 1024 px with the sidebar open the header has 640 px and the title takes about 220: grey
     * buttons in view, help included (last, as everywhere in the panel), show only their icon
     * below 1280 px; the highlighted one keeps its label.
     *
     * @param  class-string<EditSurvey|ViewSurvey>  $pageClass
     */
    #[DataProvider('pagesAndStatuses')]
    public function test_grey_buttons_in_view_show_only_their_icon_below_xl(string $pageClass, SurveyStatus $status): void
    {
        $this->artisanCommand('knowledge:sync')->assertSuccessful()->run();
        $survey = $this->surveyIn($status);
        $this->actingAs($this->userWith(self::EVERYTHING));

        $page = Livewire::test($pageClass, ['record' => $survey->id()->value]);
        $help = $this->lastHeaderAction($page);
        $this->assertInstanceOf(Action::class, $help);
        $this->assertSame('contextualHelp', $help->getName());

        foreach ($this->headerActions($page) as $item) {
            if (! $item instanceof Action || ! $item->isVisible()) {
                continue;
            }
            $this->assertSame(
                $item->getColor() === 'primary' ? null : 'xl',
                $item->getLabeledFromBreakpoint(),
                "Breakpoint of {$item->getName()}",
            );
        }
    }

    public function test_without_editing_the_read_only_page_highlights_the_results(): void
    {
        $survey = $this->surveyIn(SurveyStatus::Open);
        $this->actingAs($this->userWith(['admin.access', 'surveys:surveys.view_results']));

        $page = Livewire::test(ViewSurvey::class, ['record' => $survey->id()->value]);

        $this->assertSame(['results', ['preview_more', 'qr_code']], $this->layout($page));
        $this->assertSame(['results'], $this->highlighted($page));
    }

    public function test_a_moderator_reviews_with_approve_highlighted_and_reject_in_grey(): void
    {
        $survey = $this->surveyIn(SurveyStatus::PendingReview);
        $this->actingAs($this->userWith(['admin.access', 'surveys:surveys.moderate']));

        $page = Livewire::test(ViewSurvey::class, ['record' => $survey->id()->value]);

        $this->assertSame(['preview', 'approve', 'reject'], $this->layout($page));
        $this->assertSame(['approve'], $this->highlighted($page));
        // Nothing for them in the menu: no empty «⋯» either
        $this->assertTrue($this->menu($page)->isHidden());
    }

    /**
     * «Rechazar» is grey beside «Aprobar», but the button that sends the reason to the organizer
     * stays red, as in the survey list.
     *
     * @param  class-string<EditSurvey|ViewSurvey>  $pageClass
     */
    #[DataProvider('pages')]
    public function test_rejecting_still_confirms_in_red(string $pageClass): void
    {
        $survey = $this->surveyIn(SurveyStatus::PendingReview);
        $this->actingAs($this->userWith(self::EVERYTHING));

        $page = Livewire::test($pageClass, ['record' => $survey->id()->value])
            ->mountAction('reject')
            ->instance();
        $this->assertInstanceOf(Page::class, $page);
        $reject = $page->getMountedAction();

        $this->assertInstanceOf(Action::class, $reject);
        $this->assertSame('gray', $reject->getColor());
        $this->assertSame('danger', $reject->getModalSubmitAction()?->getColor());
    }

    /**
     * @return iterable<string, array{class-string<EditSurvey|ViewSurvey>}>
     */
    public static function pages(): iterable
    {
        yield 'edit' => [EditSurvey::class];
        yield 'read-only' => [ViewSurvey::class];
    }

    public function test_the_menu_is_a_square_button_named_more_actions(): void
    {
        $survey = $this->surveyIn(SurveyStatus::Draft);
        $this->actingAs($this->userWith(self::EVERYTHING));

        $group = $this->menu(Livewire::test(EditSurvey::class, ['record' => $survey->id()->value]));

        $this->assertTrue($group->isButton());
        $this->assertTrue($group->isLabelHidden());
        $this->assertSame('gray', $group->getColor());
        $this->assertSame(__('surveys::filament.actions.more'), $group->getLabel());
        $this->assertSame(__('surveys::filament.actions.more'), $group->getTooltip());
    }

    public function test_dangerous_actions_keep_their_colour_inside_the_menu(): void
    {
        $survey = $this->surveyIn(SurveyStatus::Open);
        $this->actingAs($this->userWith(self::EVERYTHING));

        $actions = $this->menu(Livewire::test(EditSurvey::class, ['record' => $survey->id()->value]))->getFlatActions();

        $this->assertSame('danger', $actions['delete']->getColor());
        $this->assertSame('warning', $actions['renew_public_link']->getColor());
    }

    public function test_a_survey_opened_from_the_header_shows_the_open_layout_at_once(): void
    {
        $survey = $this->surveyIn(SurveyStatus::Draft);
        $this->actingAs($this->userWith(self::EVERYTHING));

        $page = Livewire::test(EditSurvey::class, ['record' => $survey->id()->value])
            ->callAction('open');

        $this->assertSame(SurveyStatus::Open->value, SurveyModel::query()->findOrFail($survey->id()->value)->status);
        $this->assertSame(['results', 'close', ['preview_more', 'qr_code', 'duplicate', 'save_as_template', 'delete']], $this->layout($page));
    }

    /**
     * What the header shows, in order: names of visible actions, and a list for the visible part
     * of the menu. The help button depends on the guides being synced, so it is left out.
     *
     * @param  Testable<EditSurvey|ViewSurvey>  $page
     * @return list<string|list<string>>
     */
    private function layout(Testable $page): array
    {
        $layout = [];
        foreach ($this->headerActions($page) as $item) {
            if ($item instanceof ActionGroup) {
                $inside = array_keys(array_filter($item->getFlatActions(), static fn (Action $action): bool => $action->isVisible()));
                if ($inside !== []) {
                    $layout[] = array_map(strval(...), $inside);
                }

                continue;
            }
            if ($item->isVisible() && $item->getName() !== 'contextualHelp') {
                $layout[] = (string) $item->getName();
            }
        }

        return $layout;
    }

    /**
     * @param  Testable<EditSurvey|ViewSurvey>  $page
     * @return list<string> names of the visible actions outside the menu drawn in the primary colour
     */
    private function highlighted(Testable $page): array
    {
        $names = [];
        foreach ($this->headerActions($page) as $item) {
            if ($item instanceof Action && $item->isVisible() && $item->getColor() === 'primary') {
                $names[] = (string) $item->getName();
            }
        }

        return $names;
    }

    /**
     * @param  Testable<EditSurvey|ViewSurvey>  $page
     */
    private function lastHeaderAction(Testable $page): Action|ActionGroup
    {
        $actions = $this->headerActions($page);
        $last = end($actions);
        $this->assertNotFalse($last, 'The header has no actions.');

        return $last;
    }

    /**
     * @param  Testable<EditSurvey|ViewSurvey>  $page
     */
    private function menu(Testable $page): ActionGroup
    {
        foreach ($this->headerActions($page) as $item) {
            if ($item instanceof ActionGroup) {
                return $item;
            }
        }

        $this->fail('The header has no "⋯" menu.');
    }

    /**
     * @param  Testable<EditSurvey|ViewSurvey>  $page
     * @return array<Action|ActionGroup>
     */
    private function headerActions(Testable $page): array
    {
        return $page->instance()->getCachedHeaderActions();
    }

    private function surveyIn(SurveyStatus $status): Survey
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
            publicLinkEnabled: $status !== SurveyStatus::Draft,
            closesAt: new DateTimeImmutable('2030-01-10T20:00:00+00:00'),
        );
        if ($status !== SurveyStatus::Draft) {
            $survey->open(new DateTimeImmutable('2030-01-01T10:00:00+00:00'), publicToken: str_repeat('a', 32));
        }
        $this->app->make(SurveyRepositoryInterface::class)->save($survey);
        // Only the status decides the header: no need to walk the survey through review or closing
        SurveyModel::query()->whereKey($survey->id()->value)->update(['status' => $status->value]);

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
