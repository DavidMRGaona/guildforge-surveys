<?php

declare(strict_types=1);

namespace Modules\Surveys\Filament\Actions;

use App\Application\QrCodes\Enums\QrCodeFormat;
use App\Filament\Impersonation\ReadOnlyActions;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Image;
use Filament\Schemas\Components\Text;
use Filament\Support\Enums\Width;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Modules\Surveys\Application\DTOs\Results\AvailabilityResultDTO;
use Modules\Surveys\Application\Exceptions\SubjectCancelledException;
use Modules\Surveys\Application\Services\AvailabilityDateService;
use Modules\Surveys\Application\Services\ResultsService;
use Modules\Surveys\Application\Services\SurveyDuplicationService;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Application\Services\SurveyQrCodes;
use Modules\Surveys\Application\Services\SurveyReviewService;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Domain\Exceptions\InvalidSurveyDefinitionException;
use Modules\Surveys\Domain\Exceptions\InvalidSurveyStateException;
use Modules\Surveys\Domain\Exceptions\SubjectNotFoundException;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Resources\SurveyTemplateResource;
use Modules\Surveys\Filament\Support\SubjectCopyTargets;
use Modules\Surveys\Filament\Support\SurveyStateHint;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyTemplateModel;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Actions shared by the survey list, the edit page and the read-only page.
 */
final class SurveyActions
{
    public static function results(): Action
    {
        return Action::make('results')
            ->label(__('surveys::filament.results.action'))
            ->icon('heroicon-o-chart-pie')
            ->color('gray')
            ->visible(static fn (SurveyModel $record): bool => $record->status !== SurveyStatus::Draft->value)
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('viewResults', $record) === true)
            ->url(static fn (SurveyModel $record): string => SurveyResource::getUrl('results', ['record' => $record]));
    }

    /**
     * The survey as whoever answers will see it, with what is saved, in a new tab: in any
     * state, for whoever may see it here.
     */
    public static function preview(): Action
    {
        return Action::make('preview')
            ->label(__('surveys::filament.actions.preview'))
            ->tooltip(__('surveys::filament.actions.preview_help'))
            ->icon('heroicon-o-eye')
            ->color('gray')
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('view', $record) === true)
            ->url(static fn (SurveyModel $record): string => route('surveys.preview', $record->id), shouldOpenInNewTab: true);
    }

    public static function open(): Action
    {
        return Action::make('open')
            ->label(__('surveys::filament.actions.open'))
            ->icon('heroicon-o-play')
            ->color('primary')
            ->requiresConfirmation()
            // Prepared for its subject's end: opening it now sends it before, and nothing goes out then
            ->modalDescription(static fn (SurveyModel $record): string => SurveyStateHint::isAwaitingEnd($record)
                ? __('surveys::filament.actions.open_before_end_description')
                : __('surveys::filament.actions.open_description'))
            ->schema(static fn (SurveyModel $record): array => SurveyStateHint::isAwaitingEnd($record) ? [
                Checkbox::make('confirmation')
                    ->label(__('surveys::filament.actions.open_before_end_confirmation'))
                    ->accepted()
                    ->required(),
            ] : [])
            // A dismissed one is taken back first: its organizers do not see it
            ->visible(static fn (SurveyModel $record): bool => $record->status === SurveyStatus::Draft->value && ! SurveyStateHint::isDismissed($record))
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('update', $record) === true)
            ->action(static function (SurveyModel $record): void {
                self::run(static fn () => app(SurveyLifecycleService::class)->open(SurveyId::fromString($record->id)), 'open');
                $record->refresh();
            });
    }

    public static function close(): Action
    {
        return Action::make('close')
            ->label(__('surveys::filament.actions.close'))
            ->icon('heroicon-o-stop')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('surveys::filament.actions.close_description'))
            ->visible(static fn (SurveyModel $record): bool => $record->status === SurveyStatus::Open->value)
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('update', $record) === true)
            ->action(static function (SurveyModel $record): void {
                self::run(static fn () => app(SurveyLifecycleService::class)->close(SurveyId::fromString($record->id)), 'close');
                $record->refresh();
            });
    }

    /**
     * Nobody receives the survey and its organizers no longer see it; it can be taken back.
     */
    public static function dismiss(): Action
    {
        return Action::make('dismiss')
            ->label(__('surveys::filament.actions.dismiss'))
            ->icon('heroicon-o-no-symbol')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('surveys::filament.actions.dismiss_description'))
            ->visible(static fn (SurveyModel $record): bool => $record->subject_type !== null
                && $record->status === SurveyStatus::Draft->value
                && $record->opens_at === null
                && $record->dismissed_at === null)
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('update', $record) === true)
            ->action(static function (SurveyModel $record): void {
                self::run(static fn () => app(SurveyLifecycleService::class)->dismiss(SurveyId::fromString($record->id)), 'dismiss');
                $record->refresh();
            });
    }

    /**
     * Takes a dismissed survey back, unless what it is about was cancelled.
     */
    public static function takeBack(): Action
    {
        return Action::make('take_back')
            ->label(__('surveys::filament.actions.take_back'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(static fn (SurveyModel $record): string => $record->subject_end_key !== null && $record->subject_ended_at === null
                ? __('surveys::filament.actions.take_back_awaiting_description')
                : __('surveys::filament.actions.take_back_description'))
            ->visible(static fn (SurveyModel $record): bool => $record->status === SurveyStatus::Draft->value && SurveyStateHint::isDismissed($record))
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('update', $record) === true)
            ->action(static function (SurveyModel $record): void {
                try {
                    self::run(static fn () => app(SurveyLifecycleService::class)->takeBack(SurveyId::fromString($record->id)), 'take_back');
                } catch (SubjectCancelledException) {
                    Notification::make()->danger()->title(__('surveys::filament.actions.take_back_cancelled'))->send();
                }
                $record->refresh();
            });
    }

    /**
     * Fixes the date of a closed availability survey among its slots, the best first. It is told
     * to everyone and cannot change, so the box saying so must be ticked.
     */
    public static function chooseDate(): Action
    {
        return Action::make('choose_date')
            ->label(__('surveys::filament.actions.choose_date'))
            ->icon('heroicon-o-calendar-days')
            ->modalHeading(__('surveys::filament.actions.choose_date_heading'))
            ->modalDescription(__('surveys::filament.actions.choose_date_description'))
            ->modalSubmitActionLabel(__('surveys::filament.actions.choose_date_submit'))
            ->visible(static fn (SurveyModel $record): bool => $record->kind === SurveyKind::Availability->value
                && $record->status === SurveyStatus::Closed->value
                && $record->chosen_slot_id === null)
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('update', $record) === true)
            ->schema(static fn (SurveyModel $record): array => [
                Select::make('slot_id')
                    ->label(__('surveys::filament.actions.choose_date_slot'))
                    ->options(self::slotOptions($record))
                    ->default(self::bestSlotId($record))
                    ->required()
                    ->native(false),
                Checkbox::make('confirmed')
                    ->label(__('surveys::filament.actions.choose_date_confirm'))
                    ->accepted()
                    ->validationMessages(['accepted' => __('surveys::messages.manage.date_confirm_required')]),
            ])
            ->action(static function (SurveyModel $record, array $data): void {
                $slotId = is_string($data['slot_id'] ?? null) ? $data['slot_id'] : '';
                self::run(static fn () => app(AvailabilityDateService::class)->choose(SurveyId::fromString($record->id), $slotId), 'choose_date');
                $record->refresh();
            });
    }

    /**
     * @return array<string, string> slot id => how it reads, in the survey's order
     */
    private static function slotOptions(SurveyModel $record): array
    {
        $options = [];
        foreach (self::availability($record)->slots ?? [] as $slot) {
            $options[$slot->slotId] = mb_ucfirst($slot->label);
        }

        return $options;
    }

    private static function bestSlotId(SurveyModel $record): ?string
    {
        return self::availability($record)?->best()[0]->slotId ?? null;
    }

    private static function availability(SurveyModel $record): ?AvailabilityResultDTO
    {
        return app(ResultsService::class)->forPanel(SurveyId::fromString($record->id))->questions[0]->availability ?? null;
    }

    /**
     * Copies the public link shown next to it; nothing goes to the server.
     */
    public static function copyPublicLink(): Action
    {
        return Action::make('copy_public_link')
            ->label(__('surveys::filament.survey.public_link.copy'))
            ->icon('heroicon-o-clipboard-document')
            ->color('gray')
            ->size('sm')
            ->alpineClickHandler(static function (SurveyModel $record): string {
                $url = Js::from(SurveyResource::publicLinkUrl($record));
                $message = Js::from(__('surveys::filament.survey.public_link.copied'));

                return "window.navigator.clipboard.writeText({$url}); \$tooltip({$message}, { theme: \$store.theme, timeout: 2000 })";
            });
    }

    /**
     * The address already shared, drawn to show on a screen or put on a poster (surveys#175): the
     * public link while the survey has one, the signed-in address otherwise. Downloading changes
     * nothing, so a read-only impersonation may use it too.
     */
    public static function qrCode(): Action
    {
        return ReadOnlyActions::allow(Action::make('qr_code')
            ->label(__('surveys::filament.qr_code.action'))
            ->icon('heroicon-o-qr-code')
            ->color('gray')
            ->modalHeading(__('surveys::filament.qr_code.heading'))
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel(__('surveys::filament.qr_code.download'))
            // The sheet to print (surveys#178), with the address this dialog shows
            ->extraModalFooterActions(static fn (SurveyModel $record): array => [
                Action::make('print_qr_code')
                    ->label(__('surveys::filament.qr_code.print'))
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->url(route('surveys.qr.print', [$record->id, 'a4']), shouldOpenInNewTab: true),
            ])
            ->schema(static fn (SurveyModel $record): array => self::qrCodeSchema($record))
            ->visible(static fn (SurveyModel $record): bool => self::qrCodeUrl($record) !== null)
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('view', $record) === true)
            ->action(static fn (SurveyModel $record, array $data): ?StreamedResponse => self::downloadQrCode($record, is_string($data['format'] ?? null) ? $data['format'] : '')));
    }

    /**
     * A new public link when the old one went where it should not. The old one stops working for
     * everybody at once, so a modal and a ticked checkbox naming that consequence.
     */
    public static function renewPublicLink(): Action
    {
        return Action::make('renew_public_link')
            ->label(__('surveys::filament.actions.renew_public_link'))
            ->icon('heroicon-o-arrow-path')
            ->color('warning')
            ->modalDescription(__('surveys::filament.actions.renew_public_link_description'))
            ->modalSubmitActionLabel(__('surveys::filament.actions.renew_public_link'))
            ->schema([
                Checkbox::make('confirmation')
                    ->label(__('surveys::filament.actions.renew_public_link_confirmation'))
                    ->accepted()
                    ->required(),
            ])
            ->visible(static fn (SurveyModel $record): bool => SurveyResource::publicLinkUrl($record) !== null)
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('update', $record) === true)
            ->action(static function (SurveyModel $record): void {
                self::run(static fn () => app(SurveyLifecycleService::class)->renewPublicLink(SurveyId::fromString($record->id)), 'renew_public_link');
                $record->refresh();
            });
    }

    /**
     * Deleting takes every response with it and cannot be undone: a modal and a ticked
     * checkbox naming that consequence. Surveys are never deleted in bulk.
     */
    public static function delete(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(__('surveys::filament.actions.delete_description'))
            ->schema([
                Checkbox::make('confirmation')
                    ->label(__('surveys::filament.actions.delete_confirmation'))
                    ->accepted()
                    ->required(),
            ]);
    }

    /**
     * Approving sends a survey that never went out (its duration counted from now) or lets an open
     * one take responses again.
     */
    public static function approve(): Action
    {
        return Action::make('approve')
            ->label(__('surveys::filament.review.approve'))
            ->icon('heroicon-o-check-circle')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading(__('surveys::filament.review.approve_heading'))
            ->modalDescription(__('surveys::filament.review.approve_description'))
            ->visible(static fn (SurveyModel $record): bool => $record->status === SurveyStatus::PendingReview->value)
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('moderate', $record) === true)
            ->action(static function (SurveyModel $record): void {
                self::review(static fn () => app(SurveyReviewService::class)->approve(SurveyId::fromString($record->id), (string) auth()->id()), 'approved');
                $record->refresh();
            });
    }

    /**
     * Rejecting returns the survey to its organizer with the reason, which they receive by mail.
     */
    public static function reject(): Action
    {
        return Action::make('reject')
            ->label(__('surveys::filament.review.reject'))
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->modalHeading(__('surveys::filament.review.reject_heading'))
            ->modalDescription(__('surveys::filament.review.reject_description'))
            ->schema([
                Textarea::make('reason')
                    ->label(__('surveys::filament.review.reason'))
                    ->placeholder(__('surveys::filament.review.reason_placeholder'))
                    ->required()
                    ->maxLength(2000),
            ])
            ->visible(static fn (SurveyModel $record): bool => $record->status === SurveyStatus::PendingReview->value)
            ->authorize(static fn (SurveyModel $record): bool => auth()->user()?->can('moderate', $record) === true)
            ->action(static function (SurveyModel $record, array $data): void {
                $reason = is_string($data['reason'] ?? null) ? $data['reason'] : '';
                self::review(static fn () => app(SurveyReviewService::class)->reject(SurveyId::fromString($record->id), (string) auth()->id(), $reason), 'rejected');
                $record->refresh();
            });
    }

    /**
     * A draft copy with the same content and settings, opened in the editor. A subject survey's
     * copy stays with its subject, which must still be there and not cancelled.
     */
    public static function duplicate(): Action
    {
        return Action::make('duplicate')
            ->label(__('surveys::filament.actions.duplicate'))
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(static fn (SurveyModel $record): string => self::copiesToOtherSubjects($record)
                ? __('surveys::filament.actions.duplicate_description_subject')
                : __('surveys::filament.actions.duplicate_description'))
            ->fillForm(static fn (SurveyModel $record): array => self::copiesToOtherSubjects($record) ? ['subject' => $record->subject_id] : [])
            ->schema(static fn (SurveyModel $record): array => self::copiesToOtherSubjects($record) ? [self::copyTargetField($record)] : [])
            ->authorize(static fn (): bool => auth()->user()?->can('create', SurveyModel::class) === true)
            ->action(static function (SurveyModel $record, Action $action, array $data): void {
                $target = self::copiesToOtherSubjects($record) && is_string($data['subject'] ?? null) && $data['subject'] !== $record->subject_id
                    ? $data['subject']
                    : null;

                try {
                    $copy = app(SurveyDuplicationService::class)->duplicate(SurveyId::fromString($record->id), (string) auth()->id(), $target);
                } catch (SubjectNotFoundException|SubjectCancelledException) {
                    Notification::make()->danger()->title(__('surveys::filament.actions.duplicate_failed'))->send();

                    return;
                }

                Notification::make()->success()->title(__('surveys::filament.actions.duplicate_done'))->send();
                $action->redirect(SurveyResource::getUrl('edit', ['record' => $copy->id()->value]));
            });
    }

    /**
     * Whether a copy may go to another subject: a subject survey whose type has linkable records
     * to search among.
     */
    private static function copiesToOtherSubjects(SurveyModel $record): bool
    {
        return is_string($record->subject_type) && app(SubjectCopyTargets::class)->isAvailable($record->subject_type);
    }

    /**
     * «Para»: the survey's own subject (as before) or another of its type, checked again on save.
     */
    private static function copyTargetField(SurveyModel $record): Select
    {
        $type = (string) $record->subject_type;
        $own = (string) $record->subject_id;

        return Select::make('subject')
            ->label(__('surveys::filament.actions.duplicate_subject'))
            ->helperText(__('surveys::filament.actions.duplicate_subject_helper'))
            ->searchable()
            ->required()
            ->getSearchResultsUsing(static fn (string $search): array => app(SubjectCopyTargets::class)->search($type, $search, (string) auth()->id()))
            ->getOptionLabelUsing(static fn (mixed $value): ?string => is_string($value) ? app(SubjectCopyTargets::class)->label($type, $value) : null)
            ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($type, $own): void {
                if ($value !== $own && (! is_string($value) || ! app(SubjectCopyTargets::class)->offers($type, $value, (string) auth()->id()))) {
                    $fail(__('surveys::filament.actions.duplicate_subject_unavailable'));
                }
            });
    }

    /**
     * A template with the survey's questions, meant for its kind of subject (or general surveys).
     */
    public static function saveAsTemplate(): Action
    {
        return Action::make('save_as_template')
            ->label(__('surveys::filament.actions.save_as_template'))
            ->icon('heroicon-o-bookmark')
            ->color('gray')
            ->modalDescription(__('surveys::filament.actions.save_as_template_description'))
            ->modalSubmitActionLabel(__('surveys::filament.actions.save_as_template_submit'))
            ->fillForm(static fn (SurveyModel $record): array => ['name' => $record->title, 'description' => $record->description])
            ->schema([
                TextInput::make('name')
                    ->label(__('surveys::filament.survey_template.fields.name'))
                    ->required()
                    ->maxLength(255),
                Textarea::make('description')
                    ->label(__('surveys::filament.survey_template.fields.description'))
                    ->rows(2),
            ])
            ->authorize(static fn (): bool => auth()->user()?->can('create', SurveyTemplateModel::class) === true)
            // An availability survey's dates only make sense once
            ->visible(static fn (SurveyModel $record): bool => SurveyKind::tryFrom($record->kind)?->allowsTemplates() === true)
            ->action(static function (SurveyModel $record, array $data): void {
                $name = is_string($data['name'] ?? null) ? $data['name'] : '';
                $description = is_string($data['description'] ?? null) && trim($data['description']) !== '' ? $data['description'] : null;

                try {
                    $template = app(SurveyDuplicationService::class)->saveAsTemplate(SurveyId::fromString($record->id), $name, $description, (string) auth()->id());
                } catch (InvalidSurveyDefinitionException) {
                    Notification::make()->danger()->title(__('surveys::filament.actions.save_as_template_failed'))->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__('surveys::filament.actions.save_as_template_done', ['name' => $template->name()]))
                    ->actions([
                        Action::make('edit_template')
                            ->label(__('surveys::filament.actions.open_template'))
                            ->url(SurveyTemplateResource::getUrl('edit', ['record' => $template->id()->value])),
                    ])
                    ->send();
            });
    }

    /**
     * @param  callable(): mixed  $decision
     */
    private static function review(callable $decision, string $done): void
    {
        try {
            $decision();
        } catch (InvalidSurveyStateException) {
            // Another moderator decided first, or the survey changed meanwhile
            Notification::make()->warning()->title(__('surveys::filament.review.already_reviewed'))->send();

            return;
        }

        Notification::make()->success()->title(__("surveys::filament.review.{$done}"))->send();
    }

    private static function qrCodeUrl(SurveyModel $record): ?string
    {
        return app(SurveyQrCodes::class)->shareUrl(SurveyId::fromString($record->id));
    }

    /**
     * The code as it will be scanned, where it leads and who answers there, and the file to take.
     *
     * @return list<Component>
     */
    private static function qrCodeSchema(SurveyModel $record): array
    {
        $url = self::qrCodeUrl($record);
        $preview = $url === null ? null : self::qrCodePreview($url);
        $public = SurveyResource::publicLinkUrl($record) !== null;

        return [
            Image::make($preview ?? '', __('surveys::filament.qr_code.preview_alt'))
                ->imageSize(240)
                ->visible($preview !== null),
            Text::make(__('surveys::filament.qr_code.render_failed'))
                ->color('danger')
                ->visible($preview === null),
            Text::make($url ?? '')
                ->extraAttributes(['class' => 'break-all font-mono']),
            Text::make(__($public ? 'surveys::filament.qr_code.public_help' : 'surveys::filament.qr_code.account_help')),
            Select::make('format')
                ->label(__('surveys::filament.qr_code.format'))
                ->options(self::qrCodeFormats())
                ->default('png-1024')
                ->native(false)
                ->selectablePlaceholder(false)
                ->required(),
        ];
    }

    private static function qrCodePreview(string $url): ?string
    {
        try {
            return app(SurveyQrCodes::class)->render($url, QrCodeFormat::Svg)->dataUri();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private static function qrCodeFormats(): array
    {
        $formats = ['svg' => (string) __('surveys::filament.qr_code.formats.svg')];
        foreach (SurveyQrCodes::PNG_SIZES as $size) {
            $formats['png-'.$size] = (string) __('surveys::filament.qr_code.formats.png', ['size' => $size]);
        }

        return $formats;
    }

    /**
     * Drawn again on download, from the address the survey has now: a link renewed or a survey
     * closed while the dialog was open never ends up in the file.
     */
    private static function downloadQrCode(SurveyModel $record, string $format): ?StreamedResponse
    {
        $url = self::qrCodeUrl($record);
        if ($url === null || ! array_key_exists($format, self::qrCodeFormats())) {
            Notification::make()->danger()->title(__('surveys::filament.qr_code.unavailable'))->send();

            return null;
        }

        $isSvg = $format === 'svg';
        $size = $isSvg ? SurveyQrCodes::SVG_SIZE : (int) Str::after($format, 'png-');

        try {
            $image = app(SurveyQrCodes::class)->render($url, $isSvg ? QrCodeFormat::Svg : QrCodeFormat::Png, $size);
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title(__('surveys::filament.qr_code.render_failed'))->send();

            return null;
        }

        return response()->streamDownload(
            static function () use ($image): void {
                echo $image->contents;
            },
            app(SurveyQrCodes::class)->fileName($record->title, $image, $size),
            ['Content-Type' => $image->mimeType()],
        );
    }

    /**
     * @param  callable(): mixed  $change
     */
    private static function run(
        callable $change, string $action): void
    {
        try {
            $change();
        } catch (InvalidSurveyStateException) {
            Notification::make()->danger()->title(__("surveys::filament.actions.{$action}_failed"))->send();

            return;
        }

        Notification::make()->success()->title(__("surveys::filament.actions.{$action}_done"))->send();
    }
}
