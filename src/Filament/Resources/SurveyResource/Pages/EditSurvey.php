<?php

declare(strict_types=1);

namespace Modules\Surveys\Filament\Resources\SurveyResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use DateTimeImmutable;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Exceptions\InvalidSurveyDefinitionException;
use Modules\Surveys\Domain\Exceptions\InvalidSurveyStateException;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\Services\SurveyDefinitionValidator;
use Modules\Surveys\Domain\ValueObjects\Definition\DefinitionViolation;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Filament\Actions\SurveyHeaderActions;
use Modules\Surveys\Filament\Concerns\HandlesDefinitionErrors;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Support\DefinitionFormState;
use Modules\Surveys\Filament\Support\SurveyFormData;

final class EditSurvey extends EditRecord
{
    use HandlesDefinitionErrors;
    use HasKnowledgeGuideAction;

    protected static string $resource = SurveyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...SurveyHeaderActions::forEditPage(fn () => $this->refreshFormData(SurveyFormData::SET_BY_STATUS)),
            ...SurveyHeaderActions::help($this->knowledgeGuideAction('surveys.panel.open-share-close')),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return SurveyFormData::forFill($data);
    }

    /**
     * Every change goes through the survey's own rules; a rule broken by a forged request
     * (the form already disables what may not change) shows as an error on its field.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        // Saving writes the survey's whole row: it is read once held, never from before
        DB::transaction(function () use ($record, $data): void {
            $surveys = app(SurveyRepositoryInterface::class);
            $survey = $surveys->findForUpdate(SurveyId::fromString((string) $record->getKey()));
            $hasResponses = $surveys->hasResponses($survey->id());
            $this->withDefinitionErrors(static function () use ($survey, $data, $hasResponses): void {
                $survey->replaceDefinition(DefinitionFormState::fromFormData($data), $hasResponses, new SurveyDefinitionValidator);
            });

            $this->onField('data.title', fn () => $survey->editDetails(
                array_key_exists('title', $data) ? (string) $data['title'] : $survey->title(),
                array_key_exists('description', $data) ? SurveyFormData::nullableText($data, 'description') : $survey->description(),
                $hasResponses,
            ));
            $this->onField('data.anonymous', fn () => $survey->changeAnonymity((bool) ($data['anonymous'] ?? $survey->isAnonymous()), $hasResponses));
            if (array_key_exists('audience_type', $data)) {
                $this->onField('data.audience_type', fn () => $survey->changeAudience(
                    SurveyFormData::audienceType($data),
                    SurveyFormData::audienceRoles($data),
                    (bool) ($data['public_link_enabled'] ?? $survey->isPublicLinkEnabled()),
                    $hasResponses,
                    array_key_exists('public_link_mode', $data) ? SurveyFormData::publicLinkMode($data) : null,
                ));
            }
            // Only in the data while the box shows: a general survey that is still a draft
            if (array_key_exists('announce_in_channels', $data)) {
                $this->onField('data.announce_in_channels', fn () => $survey->chooseChannelAnnouncement((bool) $data['announce_in_channels']));
            }
            // Not in the data once the survey closed: the box is disabled then
            if (array_key_exists('closing_summary', $data)) {
                $this->onField('data.closing_summary', fn () => $survey->chooseClosingSummary((bool) $data['closing_summary']));
            }
            // Only in the data while the survey waits for its subject's end; the hours only when it
            // goes out by itself
            if (array_key_exists('send_on_end', $data) && $survey->isAwaitingSubjectEnd()) {
                $survey->chooseEndSending((bool) $data['send_on_end'], SurveyFormData::sendDelayHours($data) ?? $survey->sendDelayHours());
            }
            // Only in the data while the survey has to go out: its closing date is not chosen then
            if (array_key_exists('duration_days', $data)) {
                $this->onField('data.duration_days', fn () => $survey->changeDuration(SurveyFormData::durationDays($data)));
            }
            $closesAt = array_key_exists('closes_at', $data) ? SurveyFormData::closesAt($data) : $survey->closesAt();
            if (! $closesAt instanceof DateTimeImmutable && $this->openedSinceShown($survey)) {
                $closesAt = $survey->closesAt();
            }
            $this->onField('data.closes_at', fn () => $survey->reschedule($closesAt, SurveyFormData::reminderHoursBefore($data), now()->toDateTimeImmutable()));
            $survey->changeResults(SurveyFormData::results($data, $survey->results()));

            $surveys->save($survey);
        });

        return $record->refresh();
    }

    /**
     * Whether the survey went out after this page was shown (by itself, or opened elsewhere): the
     * closing date it got then is not in the form, whose empty field must not erase it.
     */
    private function openedSinceShown(Survey $survey): bool
    {
        return $survey->wasOpened() && ($this->data['opens_at'] ?? null) === null;
    }

    /**
     * @param  callable(): void  $change
     *
     * @throws ValidationException
     */
    private function onField(string $field, callable $change): void
    {
        try {
            $change();
        } catch (InvalidSurveyStateException) {
            throw ValidationException::withMessages([$field => __("surveys::messages.state_errors.{$this->stateErrorKey($field)}")]);
        } catch (InvalidSurveyDefinitionException $exception) {
            // A change the content does not allow (a PDF question on an anonymous survey, a file
            // question on an open link): said on the field that was changed
            throw ValidationException::withMessages([$field => array_map(
                static fn (DefinitionViolation $violation): string => (string) __("surveys::messages.definition_errors.{$violation->messageKey}"),
                $exception->violations,
            )]);
        }
    }

    private function stateErrorKey(string $field): string
    {
        return match ($field) {
            'data.anonymous' => 'anonymity',
            'data.audience_type' => 'audience_fixed',
            'data.closes_at', 'data.duration_days' => 'closing_date',
            'data.announce_in_channels' => 'announcement_fixed',
            'data.closing_summary' => 'closing_summary_fixed',
            default => 'locked_by_responses',
        };
    }
}
