<?php

declare(strict_types=1);

namespace Modules\Surveys\Filament\Resources;

use App\Filament\Actions\RowDetailsAction;
use App\Filament\Resources\BaseResource;
use App\Filament\Support\PanelNavigationGroup;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\PublicLinkMode;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Domain\Repositories\SurveyTemplateRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Domain\ValueObjects\SurveyTemplateId;
use Modules\Surveys\Domain\ValueObjects\TemplateUses;
use Modules\Surveys\Filament\Actions\SurveyActions;
use Modules\Surveys\Filament\Forms\DefinitionEditor;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages;
use Modules\Surveys\Filament\Support\DefinitionFormState;
use Modules\Surveys\Filament\Support\SubjectTypeOptions;
use Modules\Surveys\Filament\Support\SurveyStateHint;
use Modules\Surveys\Filament\Support\TemplateOptions;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Services\SurveySettings;

final class SurveyResource extends BaseResource
{
    protected static ?string $model = SurveyModel::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'title';

    public static function getNavigationGroup(): string
    {
        return PanelNavigationGroup::Communication->getLabel();
    }

    public static function getNavigationLabel(): string
    {
        return __('surveys::filament.survey.plural_label');
    }

    public static function getModelLabel(): string
    {
        return __('surveys::filament.survey.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('surveys::filament.survey.plural_label');
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        if (! $record instanceof SurveyModel) {
            return [];
        }

        return [
            __('surveys::filament.survey.fields.status') => self::statusOptions()[$record->status] ?? $record->status,
        ];
    }

    public static function form(Schema $schema): Schema
    {
        $hasResponses = static fn (?SurveyModel $record): bool => $record instanceof SurveyModel && $record->responses()->exists();
        $notDraft = static fn (?SurveyModel $record): bool => $record instanceof SurveyModel && $record->status !== SurveyStatus::Draft->value;

        return $schema
            ->components([
                Section::make(__('surveys::filament.survey.sections.general'))
                    ->schema([
                        TextEntry::make('about')
                            ->label(__('surveys::filament.survey.fields.subject'))
                            ->state(static fn (?SurveyModel $record): ?string => self::about($record))
                            ->visible(static fn (?SurveyModel $record): bool => self::about($record) !== null),
                        TextEntry::make('state')
                            ->label(__('surveys::filament.survey.fields.status'))
                            ->state(static fn (?SurveyModel $record): ?string => $record instanceof SurveyModel ? SurveyStateHint::for($record) : null)
                            ->visible(static fn (?SurveyModel $record): bool => $record instanceof SurveyModel && SurveyStateHint::for($record) !== null),
                        Select::make('template_id')
                            ->label(__('surveys::filament.survey.fields.template'))
                            ->helperText(__('surveys::filament.survey.fields.template_help'))
                            ->options(static fn (): array => TemplateOptions::for(TemplateUses::GENERAL))
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(self::copyTemplate(...))
                            ->visibleOn('create')
                            ->columnSpanFull(),
                        TextInput::make('title')
                            ->label(__('surveys::filament.survey.fields.title'))
                            ->required()
                            ->maxLength(255)
                            ->disabled($hasResponses),
                        Textarea::make('description')
                            ->label(__('surveys::filament.survey.fields.description'))
                            ->rows(2)
                            ->disabled($hasResponses),
                    ]),
                // How it goes out once its subject ends, as in the organizer's editor
                Section::make(__('surveys::filament.survey.sections.end_sending'))
                    ->schema([
                        Toggle::make('send_on_end')
                            ->label(__('surveys::filament.survey.fields.send_on_end'))
                            ->helperText(__('surveys::filament.survey.fields.send_on_end_help'))
                            ->live(),
                        TextInput::make('send_delay_hours')
                            ->label(__('surveys::filament.survey.fields.send_delay_hours'))
                            ->helperText(__('surveys::filament.survey.fields.send_delay_hours_help'))
                            ->required()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(8760)
                            ->suffix(__('surveys::filament.survey.fields.hours'))
                            ->visible(static fn (Get $get): bool => (bool) $get('send_on_end')),
                    ])
                    ->columns(2)
                    ->visible(static fn (?SurveyModel $record): bool => $record instanceof SurveyModel && SurveyStateHint::isAwaitingEnd($record)),
                // Shown again while the survey takes responses, so the link can be shared after opening
                Section::make(__('surveys::filament.survey.sections.public_link'))
                    ->schema([
                        TextEntry::make('public_link_url')
                            ->label(__('surveys::filament.survey.fields.public_link_url'))
                            ->state(static fn (?SurveyModel $record): ?string => $record instanceof SurveyModel ? self::publicLinkUrl($record) : null)
                            ->fontFamily('mono')
                            ->extraAttributes(['class' => 'break-all'])
                            ->belowContent(SurveyActions::copyPublicLink())
                            ->columnSpanFull(),
                        TextEntry::make('public_link_current_mode')
                            ->label(__('surveys::filament.survey.fields.public_link_mode'))
                            ->state(static fn (?SurveyModel $record): ?string => $record instanceof SurveyModel ? (string) __("surveys::filament.survey.public_link_modes.{$record->public_link_mode}") : null)
                            ->belowContent(static fn (?SurveyModel $record): ?string => $record instanceof SurveyModel ? (string) __("surveys::filament.survey.public_link_modes.{$record->public_link_mode}_help") : null)
                            ->columnSpanFull(),
                    ])
                    ->visible(static fn (?SurveyModel $record): bool => $record instanceof SurveyModel && self::publicLinkUrl($record) !== null),
                Section::make(__('surveys::filament.definition.title'))
                    ->description(static fn (?SurveyModel $record): ?string => $hasResponses($record) ? (string) __('surveys::filament.survey.locked_by_responses') : null)
                    ->schema([...DefinitionEditor::quizFields(contentLocked: $hasResponses), DefinitionEditor::make(contentLocked: $hasResponses)]),
                Section::make(__('surveys::filament.survey.sections.audience'))
                    ->schema([
                        Toggle::make('anonymous')
                            ->label(__('surveys::filament.survey.fields.anonymous'))
                            ->helperText(__('surveys::filament.survey.fields.anonymous_help'))
                            ->default(static fn (): bool => app(SurveySettings::class)->anonymousByDefault())
                            ->live()
                            ->disabled(static fn (?SurveyModel $record): bool => $record instanceof SurveyModel && ($record->anonymous || $hasResponses($record))),
                        // A subject's survey shows its audience and keeps it: still sent while a
                        // draft, so the public link beside it can change and the only option
                        // accepted is the subject's participants
                        Select::make('audience_type')
                            ->label(__('surveys::filament.survey.fields.audience'))
                            ->options(static fn (?SurveyModel $record): array => self::audienceOptions($record))
                            ->default(AudienceType::AllUsers->value)
                            ->required()
                            ->native(false)
                            ->live()
                            ->disabled(static fn (?SurveyModel $record): bool => $notDraft($record) || self::isSubjectSurvey($record))
                            ->dehydrated(static fn (?SurveyModel $record): bool => ! $notDraft($record)),
                        Select::make('audience_roles')
                            ->label(__('surveys::filament.survey.fields.audience_roles'))
                            ->options(static fn (): array => RoleModel::query()->orderBy('display_name')->pluck('display_name', 'name')->all())
                            ->multiple()
                            ->required()
                            ->visible(static fn (Get $get): bool => $get('audience_type') === AudienceType::Roles->value)
                            ->disabled($notDraft),
                        Toggle::make('public_link_enabled')
                            ->label(__('surveys::filament.survey.fields.public_link'))
                            ->helperText(__('surveys::filament.survey.fields.public_link_help'))
                            ->live()
                            ->disabled($notDraft),
                        Radio::make('public_link_mode')
                            ->label(__('surveys::filament.survey.fields.public_link_mode'))
                            ->options([
                                PublicLinkMode::VerifiedEmail->value => __('surveys::filament.survey.public_link_modes.verified_email'),
                                PublicLinkMode::Open->value => __('surveys::filament.survey.public_link_modes.open'),
                            ])
                            ->descriptions([
                                PublicLinkMode::VerifiedEmail->value => __('surveys::filament.survey.public_link_modes.verified_email_help'),
                                PublicLinkMode::Open->value => __('surveys::filament.survey.public_link_modes.open_help'),
                            ])
                            ->default(PublicLinkMode::VerifiedEmail->value)
                            ->required()
                            ->visible(static fn (Get $get): bool => (bool) $get('public_link_enabled'))
                            ->disabled($notDraft),
                        self::announceInChannelsToggle()
                            ->visible(static fn (?SurveyModel $record): bool => ! $record instanceof SurveyModel || $record->subject_type === null)
                            ->disabled($notDraft),
                    ])
                    ->columns(2),
                Section::make(__('surveys::filament.survey.sections.schedule'))
                    ->schema([
                        // Opening counts these days and sets the closing date, so until then the
                        // days are what can be chosen (as in the organizer's editor)
                        TextInput::make('duration_days')
                            ->label(__('surveys::filament.survey.fields.duration_days'))
                            ->helperText(__('surveys::filament.survey.fields.duration_days_help'))
                            ->integer()
                            ->minValue(1)
                            ->maxValue(365)
                            ->suffix(__('surveys::filament.survey.fields.days'))
                            ->visible(self::lastsFromOpening(...)),
                        DateTimePicker::make('closes_at')
                            ->label(__('surveys::filament.survey.fields.closes_at'))
                            ->native(false)
                            ->displayFormat('d/m/Y H:i')
                            ->seconds(false)
                            ->hidden(self::lastsFromOpening(...))
                            ->default(static fn (): string => now()->addDays(app(SurveySettings::class)->defaultCloseDays())->startOfHour()->toDateTimeString()),
                        TextInput::make('reminder_hours_before')
                            ->label(__('surveys::filament.survey.fields.reminder'))
                            ->helperText(__('surveys::filament.survey.fields.reminder_help'))
                            ->integer()
                            ->minValue(1)
                            ->maxValue(168)
                            ->suffix(__('surveys::filament.survey.fields.hours')),
                        self::closingSummaryToggle()
                            ->disabled(static fn (?SurveyModel $record): bool => $record instanceof SurveyModel && $record->status === SurveyStatus::Closed->value)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make(__('surveys::filament.survey.sections.results'))
                    ->schema([
                        Toggle::make('live_results')
                            ->label(__('surveys::filament.survey.fields.live_results'))
                            ->helperText(static fn (Get $get): string => $get('anonymous') === true
                                ? __('surveys::filament.survey.fields.live_results_anonymous_help')
                                : __('surveys::filament.survey.fields.live_results_help')),
                        Toggle::make('visible_to_respondents')
                            ->label(__('surveys::filament.survey.fields.visible_to_respondents')),
                    ])
                    ->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn ($query) => $query->withCount('responses'))
            ->columns([
                TextColumn::make('title')
                    ->label(__('surveys::filament.survey.fields.title'))
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->wrapHeader(),
                // From the snapshot, so it outlives the subject and the module that offered it
                TextColumn::make('subject')
                    ->label(__('surveys::filament.survey.fields.subject'))
                    ->state(static fn (SurveyModel $record): string => is_string($record->subject_snapshot['title'] ?? null)
                        ? $record->subject_snapshot['title']
                        : SubjectTypeOptions::label(TemplateUses::GENERAL))
                    ->description(static fn (SurveyModel $record): ?string => $record->subject_type === null ? null : SubjectTypeOptions::label($record->subject_type))
                    ->searchable(query: static fn (Builder $query, string $search): Builder => $query->whereLike('subject_snapshot->title', "%{$search}%"))
                    ->wrap()
                    ->visibleFrom('xl')
                    ->wrapHeader(),
                TextColumn::make('kind')
                    ->label(__('surveys::filament.fields.kind'))
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => SurveyTemplateResource::kindOptions()[$state] ?? $state)
                    ->visibleFrom('md')
                    ->wrapHeader(),
                TextColumn::make('status')
                    ->label(__('surveys::filament.survey.fields.status'))
                    ->badge()
                    ->color(static fn (string $state): string => match ($state) {
                        SurveyStatus::Open->value => 'success',
                        SurveyStatus::Closed->value => 'gray',
                        SurveyStatus::PendingReview->value => 'info',
                        default => 'warning',
                    })
                    ->formatStateUsing(static fn (string $state): string => self::statusOptions()[$state] ?? $state)
                    // When a draft goes out, that it will not or why it was rejected
                    ->description(static fn (SurveyModel $record): ?string => ($hint = SurveyStateHint::for($record)) === null ? null : Str::limit($hint, 80))
                    ->wrap()
                    ->wrapHeader(),
                IconColumn::make('anonymous')
                    ->label(__('surveys::filament.survey.fields.anonymous'))
                    ->boolean()
                    ->visibleFrom('2xl')
                    ->wrapHeader(),
                TextColumn::make('closes_at')
                    ->label(__('surveys::filament.survey.fields.closes_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->visibleFrom('xl')
                    ->wrapHeader(),
                TextColumn::make('responses_count')
                    ->label(__('surveys::filament.survey.fields.responses'))
                    ->alignCenter()
                    ->numeric()
                    ->visibleFrom('sm')
                    ->wrapHeader(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('subject_type')
                    ->label(__('surveys::filament.survey.fields.subject_type'))
                    ->options(static fn (): array => SubjectTypeOptions::options(
                        SurveyModel::query()->whereNotNull('subject_type')->distinct()->orderBy('subject_type')->pluck('subject_type'),
                    ))
                    ->query(static function (Builder $query, array $data): Builder {
                        $type = $data['value'] ?? null;
                        if (! is_string($type) || $type === '') {
                            return $query;
                        }

                        return $type === TemplateUses::GENERAL ? $query->whereNull('subject_type') : $query->where('subject_type', $type);
                    }),
                SelectFilter::make('kind')
                    ->label(__('surveys::filament.fields.kind'))
                    ->options(SurveyTemplateResource::kindOptions()),
            ])
            ->recordActions([
                // One menu: 10 labelled actions made the table overflow its container
                ActionGroup::make([
                    RowDetailsAction::make(),
                    // Moderators without surveys.manage read the survey they review here
                    ViewAction::make()->visible(static fn (SurveyModel $record): bool => auth()->user()?->can('update', $record) !== true),
                    EditAction::make(),
                    SurveyActions::approve(),
                    SurveyActions::reject(),
                    SurveyActions::results(),
                    SurveyActions::open(),
                    SurveyActions::close(),
                    SurveyActions::dismiss(),
                    SurveyActions::takeBack(),
                    SurveyActions::duplicate(),
                    SurveyActions::saveAsTemplate(),
                    SurveyActions::delete(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSurveys::route('/'),
            'create' => Pages\CreateSurvey::route('/create'),
            'edit' => Pages\EditSurvey::route('/{record}/edit'),
            'view' => Pages\ViewSurvey::route('/{record}'),
            'results' => Pages\ViewSurveyResults::route('/{record}/results'),
        ];
    }

    /**
     * The survey's public link while it takes responses, null otherwise.
     */
    public static function publicLinkUrl(SurveyModel $record): ?string
    {
        $link = app(SurveyLifecycleService::class)->publicLink(SurveyId::fromString($record->id));

        return $link === null ? null : route('surveys.public', [$record->id, $link->token]);
    }

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return array_combine(
            array_map(static fn (SurveyStatus $status): string => $status->value, SurveyStatus::cases()),
            array_map(static fn (SurveyStatus $status): string => __("surveys::filament.statuses.{$status->value}"), SurveyStatus::cases()),
        );
    }

    /**
     * Whether opening a general survey announces it on the channels: it starts from the setting
     * and is chosen while the survey is a draft.
     */
    public static function announceInChannelsToggle(): Toggle
    {
        return Toggle::make('announce_in_channels')
            ->label(__('surveys::filament.survey.fields.announce_in_channels'))
            ->helperText(__('surveys::filament.survey.fields.announce_in_channels_help'))
            ->default(static fn (): bool => app(SurveySettings::class)->announceInChannelsByDefault());
    }

    /**
     * Whether closing mails a summary of the results: it starts from the setting and is chosen
     * until the survey closes.
     */
    public static function closingSummaryToggle(): Toggle
    {
        return Toggle::make('closing_summary')
            ->label(__('surveys::filament.survey.fields.closing_summary'))
            ->helperText(__('surveys::filament.survey.fields.closing_summary_help'))
            ->default(static fn (): bool => app(SurveySettings::class)->closingSummaryByDefault());
    }

    /**
     * The audiences a survey made in the panel may have. A subject's survey has only its own,
     * the subject's participants, which come from its source.
     *
     * @return array<string, string>
     */
    public static function audienceOptions(?SurveyModel $record = null): array
    {
        if (self::isSubjectSurvey($record)) {
            return [AudienceType::Subject->value => (string) __('surveys::filament.audiences.subject', [
                'type' => SubjectTypeOptions::label((string) $record->subject_type),
            ])];
        }

        $options = [];
        foreach ([AudienceType::AllUsers, AudienceType::AssociationMembers, AudienceType::Roles] as $type) {
            $options[$type->value] = __("surveys::filament.audiences.{$type->value}");
        }

        return $options;
    }

    /**
     * What the survey is about, with its type; null for a general one. From the snapshot, so it
     * outlives the subject and the module that offered it.
     */
    private static function about(?SurveyModel $record): ?string
    {
        if (! self::isSubjectSurvey($record) || ! is_string($record->subject_snapshot['title'] ?? null)) {
            return null;
        }

        return "{$record->subject_snapshot['title']} (".SubjectTypeOptions::label((string) $record->subject_type).')';
    }

    /**
     * Whether the survey still has to go out and will stay open some days from then.
     */
    private static function lastsFromOpening(?SurveyModel $record): bool
    {
        return $record instanceof SurveyModel && $record->duration_days !== null && $record->opens_at === null;
    }

    /**
     * @phpstan-assert-if-true SurveyModel $record
     */
    private static function isSubjectSurvey(?SurveyModel $record): bool
    {
        return $record instanceof SurveyModel && $record->subject_type !== null;
    }

    /**
     * Starting from a template copies its questions with new ids and the same keys and options.
     */
    private static function copyTemplate(?string $state, Set $set): void
    {
        if ($state === null || $state === '') {
            return;
        }

        $template = app(SurveyTemplateRepositoryInterface::class)->find(SurveyTemplateId::fromString($state));
        if ($template === null) {
            return;
        }

        foreach (DefinitionFormState::formFill(DefinitionFormState::withFreshQuestionIds($template->definition())) as $field => $value) {
            $set($field, $value);
        }
    }
}
