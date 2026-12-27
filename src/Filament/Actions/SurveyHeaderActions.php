<?php

declare(strict_types=1);

namespace Modules\Surveys\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;

/**
 * The header of the edit and read-only pages: what is usual in each state in view, one of them
 * highlighted in the panel's primary colour, and the rest in a «⋯» menu (surveys#162).
 *
 * The order is fixed and each action decides on render whether it shows, so the header follows
 * a change made in the same request (opening, approving). An action that moves between the view
 * and the menu with the state is there twice, under two names.
 */
final class SurveyHeaderActions
{
    /**
     * @param  Closure(): void  $refresh  run after a change of status, to show it in the form
     * @return array<Action|ActionGroup>
     */
    public static function forEditPage(Closure $refresh): array
    {
        return [
            self::compact(self::previewInView()),
            self::resultsInView()->color('primary'),
            SurveyActions::approve()->after($refresh),
            self::rejectInView()->after($refresh),
            SurveyActions::open()->after($refresh),
            self::compact(SurveyActions::close())->after($refresh),
            self::menu([
                self::previewInMenu(),
                self::resultsInMenu(),
                SurveyActions::qrCode(),
                SurveyActions::renewPublicLink(),
                SurveyActions::dismiss()->after($refresh),
                SurveyActions::takeBack()->after($refresh),
                SurveyActions::duplicate(),
                SurveyActions::saveAsTemplate(),
                SurveyActions::delete(),
            ]),
        ];
    }

    /**
     * Editing is what the read-only page leads to, except while a moderator decides.
     *
     * @param  Closure(): void  $refresh  run after a change of status, to show it in the form
     * @return array<Action|ActionGroup>
     */
    public static function forReadOnlyPage(Closure $refresh): array
    {
        return [
            self::compact(self::previewInView()),
            // Highlighted only for whoever cannot edit; beside «Editar» it is one more grey button
            self::resultsInView()
                ->color(static fn (SurveyModel $record): string => self::canEdit($record) ? 'gray' : 'primary')
                ->labeledFrom(static fn (SurveyModel $record): ?string => self::canEdit($record) ? 'xl' : null),
            SurveyActions::approve()->after($refresh),
            self::rejectInView()->after($refresh),
            EditAction::make()
                ->color('primary')
                ->visible(static fn (SurveyModel $record): bool => ! self::isPendingReview($record)),
            self::menu([
                self::previewInMenu(),
                self::resultsInMenu(),
                EditAction::make('edit_more')
                    ->color('gray')
                    ->visible(static fn (SurveyModel $record): bool => self::isPendingReview($record)),
                SurveyActions::qrCode(),
                SurveyActions::renewPublicLink(),
                SurveyActions::dismiss()->after($refresh),
                SurveyActions::takeBack()->after($refresh),
                SurveyActions::duplicate(),
                SurveyActions::saveAsTemplate(),
            ]),
        ];
    }

    /**
     * «Ayuda sobre esta pantalla», last as in the rest of the panel, but compact like the other
     * grey buttons: its label alone is wider than the room the title leaves at 1024 px.
     *
     * @return list<Action>
     */
    public static function help(?Action $help): array
    {
        return $help instanceof Action ? [self::compact($help)] : [];
    }

    /**
     * A grey button in view shows only its icon below 1280 px, so the header fits in one row
     * beside the title with the sidebar open (at 1024 px the header has 640 px and the title takes
     * about 220). The highlighted action always keeps its label.
     */
    private static function compact(Action $action): Action
    {
        return $action->labeledFrom('xl');
    }

    /**
     * Grey beside «Aprobar», so the two decisions do not compete; the button that sends the
     * reason to the organizer stays red, as in the survey list.
     */
    private static function rejectInView(): Action
    {
        return self::compact(SurveyActions::reject())
            ->color('gray')
            ->modalSubmitAction(static fn (Action $action): Action => $action->color('danger'));
    }

    /**
     * The «⋯» button: a square grey button, as tall as the ones next to it, named on hover.
     *
     * @param  array<Action>  $actions
     */
    private static function menu(array $actions): ActionGroup
    {
        return ActionGroup::make($actions)
            ->label(__('surveys::filament.actions.more'))
            ->tooltip(__('surveys::filament.actions.more'))
            ->icon('heroicon-m-ellipsis-vertical')
            ->color('gray')
            ->button()
            ->hiddenLabel();
    }

    /**
     * Before the survey goes out, checking how it reads is the usual thing to do.
     */
    private static function previewInView(): Action
    {
        return SurveyActions::preview()
            ->visible(static fn (SurveyModel $record): bool => ! self::takesOrTookResponses($record));
    }

    private static function previewInMenu(): Action
    {
        return SurveyActions::preview()
            ->name('preview_more')
            ->visible(static fn (SurveyModel $record): bool => self::takesOrTookResponses($record));
    }

    /**
     * Once it goes out, the results are what people come for.
     */
    private static function resultsInView(): Action
    {
        return SurveyActions::results()
            ->visible(static fn (SurveyModel $record): bool => self::takesOrTookResponses($record));
    }

    /**
     * A survey sent back to review may already have responses.
     */
    private static function resultsInMenu(): Action
    {
        return SurveyActions::results()
            ->name('results_more')
            ->visible(static fn (SurveyModel $record): bool => self::isPendingReview($record));
    }

    private static function takesOrTookResponses(SurveyModel $record): bool
    {
        return in_array($record->status, [SurveyStatus::Open->value, SurveyStatus::Closed->value], true);
    }

    private static function isPendingReview(SurveyModel $record): bool
    {
        return $record->status === SurveyStatus::PendingReview->value;
    }

    private static function canEdit(SurveyModel $record): bool
    {
        return auth()->user()?->can('update', $record) === true;
    }
}
