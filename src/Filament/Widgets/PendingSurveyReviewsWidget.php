<?php

declare(strict_types=1);

namespace Modules\Surveys\Filament\Widgets;

use App\Application\Services\DashboardWidgetConfigServiceInterface;
use App\Filament\Actions\RowDetailsAction;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;

/**
 * Surveys changed outside the panel that wait for a moderator, oldest first. On the dashboard only
 * while there is one, and only for whoever holds surveys.moderate.
 */
final class PendingSurveyReviewsWidget extends BaseWidget
{
    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 10;

    /**
     * Whether the dashboard has it when it is loaded: with none waiting there is nothing to show
     */
    public static function canView(): bool
    {
        return self::mayModerate()
            && SurveyModel::query()->where('status', SurveyStatus::PendingReview->value)->exists();
    }

    /**
     * Filament asks canView() again at every request of the widget. Once it is on the page only the
     * permission counts: when the last survey is reviewed meanwhile, the table is empty, not forbidden.
     */
    #[Unexposed]
    public function bootCanAuthorizeAccess(): void
    {
        abort_unless(self::mayModerate(), 403);
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('surveys::filament.widgets.pending_reviews.title'))
            ->emptyStateHeading(__('surveys::filament.widgets.pending_reviews.empty'))
            ->emptyStateIcon('heroicon-o-check-circle')
            ->query(SurveyModel::query()->where('status', SurveyStatus::PendingReview->value)->orderBy('submitted_for_review_at'))
            ->columns([
                TextColumn::make('title')
                    ->label(__('surveys::filament.survey.fields.title'))
                    ->limit(40)
                    ->wrap(),
                TextColumn::make('subject')
                    ->label(__('surveys::filament.widgets.pending_reviews.subject'))
                    ->state(static fn (SurveyModel $record): ?string => is_string($record->subject_snapshot['title'] ?? null) ? $record->subject_snapshot['title'] : null)
                    ->limit(40)
                    ->visibleFrom('md')
                    ->wrapHeader(),
                TextColumn::make('submitted_by')
                    ->label(__('surveys::filament.widgets.pending_reviews.sent_by'))
                    ->formatStateUsing(static fn (?string $state): ?string => $state === null ? null : UserModel::query()->whereKey($state)->value('name'))
                    ->visibleFrom('md')
                    ->wrapHeader(),
                TextColumn::make('submitted_for_review_at')
                    ->label(__('surveys::filament.widgets.pending_reviews.sent_at'))
                    ->dateTime('d/m/Y H:i')
                    ->visibleFrom('xl')
                    ->wrapHeader(),
            ])
            ->recordActions([
                ActionGroup::make([
                    RowDetailsAction::make(),
                    Action::make('review')
                        ->label(__('surveys::filament.widgets.pending_reviews.review'))
                        ->icon('heroicon-o-eye')
                        ->url(static fn (SurveyModel $record): string => SurveyResource::getUrl('view', ['record' => $record])),
                ]),
            ])
            ->paginated([$this->limit()])
            ->defaultPaginationPageOption($this->limit());
    }

    private static function mayModerate(): bool
    {
        return auth()->user()?->can('moderate', new SurveyModel) === true;
    }

    private function limit(): int
    {
        return app(DashboardWidgetConfigServiceInterface::class)->getLimit(self::class, 5);
    }
}
