<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use DateTimeInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;

/**
 * The surveys somebody was sent, with an account or as a guest, and what they answered to the named
 * ones. All in one source: a guest is only found through the survey they were sent.
 *
 * Of an anonymous survey the copy says it was sent and that its answers cannot be related to anybody.
 * It never says whether the person answered, nor anything that gives it away (when they were
 * reminded): the administration can make this copy too, and when everybody answered the same,
 * knowing who took part tells what they said.
 */
final readonly class ParticipationPersonalDataSource implements PersonalDataSourceInterface
{
    public function __construct(
        private GuestRecords $guests,
        private ParticipationEraser $eraser,
        private AnswersInWords $answers,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function key(): string
    {
        return 'surveys.participation';
    }

    public function label(): string
    {
        return __('surveys::personal_data.participation.label');
    }

    public function describe(): array
    {
        $category = static fn (string $name, PersonalDataLegalBasis $basis): PersonalDataCategoryDTO => new PersonalDataCategoryDTO(
            __("surveys::personal_data.participation.categories.{$name}"),
            __("surveys::personal_data.participation.categories.{$name}_purpose"),
            $basis,
        );

        return [
            $category('invitations', PersonalDataLegalBasis::LegitimateInterests),
            $category('answers', PersonalDataLegalBasis::Consent),
        ];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();
        $email = $subject->email();
        $entries = [];

        if ($userId !== null) {
            $responses = SurveyResponseModel::query()->where('user_id', $userId)->get()->keyBy('survey_id');
            $received = SurveyRecipientModel::query()->where('user_id', $userId)->get()->keyBy('survey_id');
            foreach ($received->keys()->merge($responses->keys())->unique() as $surveyId) {
                $entries[] = [(string) $surveyId, $received->get($surveyId), $responses->get($surveyId)];
            }
        }

        if ($email !== null) {
            $recipients = $this->guests->recipientsWith($email);
            $responses = $this->guests->responsesOf($recipients);
            foreach ($recipients as $recipient) {
                $entries[] = [$recipient->survey_id, $recipient, $responses[$recipient->id] ?? null];
            }
        }

        if ($entries === []) {
            return PersonalDataExportDTO::nothing();
        }

        $surveys = [];
        foreach (array_chunk(array_values(array_unique(array_column($entries, 0))), 500) as $chunk) {
            foreach (SurveyModel::query()->whereKey($chunk)->get() as $survey) {
                $surveys[$survey->id] = $survey;
            }
        }
        usort($entries, static fn (array $a, array $b): int => [$surveys[$a[0]]->opens_at, $a[0]] <=> [$surveys[$b[0]]->opens_at, $b[0]]);

        $data = [];
        $records = [];
        foreach ($entries as [$surveyId, $recipient, $response]) {
            [$data[], $records[]] = $this->entry($surveys[$surveyId], $recipient, $response);
        }

        return new PersonalDataExportDTO(['surveys' => $data], $records);
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $this->eraser->person($subject->userId(), $subject->email());

        return PersonalDataErasureDTO::anonymized();
    }

    /**
     * @return array{array<string, mixed>, PersonalDataRecordDTO}
     */
    private function entry(SurveyModel $survey, ?SurveyRecipientModel $recipient, ?SurveyResponseModel $response): array
    {
        $about = $survey->subject_snapshot['title'] ?? null;
        $about = is_string($about) ? $about : null;
        $field = static fn (string $name): string => __("surveys::personal_data.participation.fields.{$name}");
        $data = ['id' => $survey->id, 'title' => $survey->title, 'about' => $about, 'anonymous' => $survey->anonymous];
        $fields = $about === null ? [] : [$field('about') => $about];

        if ($recipient instanceof SurveyRecipientModel && $recipient->user_id === null) {
            $data['guest'] = ['name' => $recipient->guest_name, 'email' => $recipient->guest_email];
            $fields[$field('name')] = $this->text($recipient->guest_name);
            $fields[$field('email')] = $recipient->guest_email ?? $field('email_forgotten');
        }

        $data['sent_at'] = $this->timezone->iso($recipient?->notified_at);
        $fields[$field('sent_at')] = $this->when($recipient?->notified_at);

        if ($survey->anonymous) {
            $data['answered'] = null;
            $data['note'] = $field('answered_anonymous');
            $fields[$field('answered')] = $field('answered_anonymous');
            $fields[$field('answers')] = $field('answers_anonymous');
        } else {
            $answers = $response instanceof SurveyResponseModel ? $this->answers->data(SurveyDefinition::fromArray($survey->definition), $response) : [];
            $data['reminded_at'] = $this->timezone->iso($recipient?->reminded_at);
            // Answered before a response pointed at its guest, and nothing tells which one is theirs
            $untold = ! $response instanceof SurveyResponseModel && $recipient instanceof SurveyRecipientModel && $this->guests->answered($recipient)
                ? $field($recipient->guest_name === null ? 'answered_without_name' : 'answered_same_name')
                : null;
            $data['answered'] = $response instanceof SurveyResponseModel || $untold !== null;
            $data['answered_on'] = $response?->submitted_on->format('Y-m-d');
            $data['answers'] = $answers;
            if ($untold !== null) {
                $data['note'] = $untold;
            }
            $fields[$field('reminded_at')] = $this->when($recipient?->reminded_at);
            $fields[$field('answered')] = $response instanceof SurveyResponseModel ? $response->submitted_on->format('d/m/Y') : $untold ?? $field('not_answered');
            $fields = $this->answers->fields($answers, $fields);
        }

        return [$data, new PersonalDataRecordDTO(__('surveys::personal_data.participation.record', ['title' => $survey->title]), $fields)];
    }

    private function when(?DateTimeInterface $instant): string
    {
        return $instant instanceof DateTimeInterface ? $this->timezone->format($instant) : $this->text(null);
    }

    private function text(?string $value): string
    {
        return $value === null || $value === '' ? __('surveys::personal_data.none') : $value;
    }
}
