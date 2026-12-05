<?php

declare(strict_types=1);

namespace Modules\Surveys\Filament\Resources\SurveyResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Modules\Surveys\Domain\Exceptions\InvalidSurveyDefinitionException;
use Modules\Surveys\Domain\Exceptions\InvalidSurveyStateException;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\Services\SurveyDefinitionValidator;
use Modules\Surveys\Domain\ValueObjects\Definition\DefinitionViolation;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Filament\Actions\SurveyActions;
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
            SurveyActions::approve()->after(fn () => $this->refreshFormData(['status'])),
            SurveyActions::reject()->after(fn () => $this->refreshFormData(['status'])),
            SurveyActions::preview(),
            SurveyActions::results(),
            SurveyActions::renewPublicLink(),
            SurveyActions::open()->after(fn () => $this->refreshFormData(['status'])),
            SurveyActions::close()->after(fn () => $this->refreshFormData(['status'])),
            SurveyActions::duplicate(),
            SurveyActions::saveAsTemplate(),
            SurveyActions::delete(),
            ...array_filter([$this->knowledgeGuideAction('surveys.panel.open-share-close')]),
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
        $surveys = app(SurveyRepositoryInterface::class);
        $survey = $surveys->findOrFail(SurveyId::fromString((string) $record->getKey()));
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
        $this->onField('data.closes_at', fn () => $survey->reschedule(SurveyFormData::closesAt($data), SurveyFormData::reminderHoursBefore($data), now()->toDateTimeImmutable()));
        $survey->changeResults(SurveyFormData::results($data, $survey->results()));

        $surveys->save($survey);

        return $record->refresh();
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
            'data.closes_at' => 'closing_date',
            'data.announce_in_channels' => 'announcement_fixed',
            'data.closing_summary' => 'closing_summary_fixed',
            default => 'locked_by_responses',
        };
    }
}
