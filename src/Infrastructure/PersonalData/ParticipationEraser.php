<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\PersonalData;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Surveys\Application\Contracts\AnswerFileStoreInterface;
use Modules\Surveys\Application\DTOs\StoredAnswerFile;
use Modules\Surveys\Application\Services\AddressMarks;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\PublicLinkMode;
use Modules\Surveys\Domain\Enums\QuestionType;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerFileModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyParticipationModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;
use Throwable;

/**
 * Takes a person out of the surveys they got and answered, and leaves every count as it was: the
 * response stays with its options, scales and dates; what it says in words and its files go. An
 * anonymous survey's responses are never read nor touched: nothing says whose they are.
 *
 * Database only and without model events, so a preview that is rolled back leaves no trace; files
 * go once the change commits. The surveys are locked first, always in the same order: a response on
 * its way holds the same lock, so it is seen here or refused there.
 */
final readonly class ParticipationEraser
{
    private const int CHUNK = 500;

    public function __construct(
        private GuestRecords $guests,
        private AnswerFileStoreInterface $files,
    ) {}

    /**
     * Whoever has this address and no account. The surveys about to open are held too: one may be
     * taking its guests from its activity right now, and nobody could see them here yet. The address
     * is looked for once everything is held.
     */
    public function address(#[\SensitiveParameter] string $email): void
    {
        DB::transaction(function () use ($email): void {
            $this->lock([
                ...array_map(static fn (SurveyRecipientModel $recipient): string => $recipient->survey_id, $this->guests->recipientsWith($email)),
                ...SurveyModel::query()->where('audience_type', AudienceType::Subject->value)->whereNull('opens_at')->pluck('id')->all(),
            ]);

            $this->guests(array_map(static fn (SurveyRecipientModel $recipient): string => $recipient->id, $this->guests->recipientsWith($email)));
        });
    }

    /**
     * Guests become nobody: no name, address, reference nor link.
     *
     * @param  list<string>  $recipientIds
     * @param  list<string>  $responseIds  named responses of guests nothing else leads to
     */
    public function guests(array $recipientIds, array $responseIds = []): void
    {
        DB::transaction(function () use ($recipientIds, $responseIds): void {
            $surveys = $this->lock([
                ...$this->surveyIdsOf(SurveyRecipientModel::query(), $recipientIds),
                ...$this->surveyIdsOf(SurveyResponseModel::query(), $responseIds),
            ]);

            // Read again under the locks: the survey may have closed meanwhile
            $recipients = [];
            foreach (array_chunk($recipientIds, self::CHUNK) as $chunk) {
                array_push($recipients, ...SurveyRecipientModel::query()->whereNull('user_id')->whereKey($chunk)->get()->all());
            }

            $own = array_map(static fn (SurveyResponseModel $response): string => $response->id, array_values($this->guests->responsesOf($recipients)));
            $this->strip($surveys, array_values(array_unique([...$own, ...$responseIds])), [
                'guest_name' => __('surveys::personal_data.anonymous_guest'),
                'recipient_id' => null,
            ]);

            foreach ($recipients as $recipient) {
                $mark = $this->markFor($surveys[$recipient->survey_id], $recipient);

                if ($recipient->token_hash !== null) {
                    SurveyParticipationModel::query()->where('survey_id', $recipient->survey_id)->where('token_hash', $recipient->token_hash)->update(['token_hash' => null]);
                }

                SurveyRecipientModel::query()->whereKey($recipient->id)->update([
                    'guest_reference' => $mark,
                    'guest_name' => null,
                    'guest_email' => null,
                    'token' => null,
                    'token_hash' => null,
                    'email_fingerprint' => null,
                ]);
            }
        });
    }

    /**
     * An account keeps its id on what it got and answered: it names nobody once the core has
     * anonymized the account.
     */
    public function account(string $userId): void
    {
        DB::transaction(function () use ($userId): void {
            $surveys = $this->lock([
                ...SurveyResponseModel::query()->where('user_id', $userId)->pluck('survey_id')->all(),
                ...SurveyRecipientModel::query()
                    ->where('user_id', $userId)
                    ->whereIn('survey_id', SurveyModel::query()->where('status', '!=', SurveyStatus::Closed->value)->select('id'))
                    ->pluck('survey_id')->all(),
            ]);

            $this->strip($surveys, array_values(SurveyResponseModel::query()->where('user_id', $userId)->pluck('id')->all()), ['guest_name' => null]);
            $this->markAccount($surveys, $userId);
        });
    }

    /**
     * @param  array<string, SurveyModel>  $surveys
     * @param  list<string>  $responseIds
     * @param  array<string, mixed>  $values
     */
    private function strip(array $surveys, array $responseIds, array $values): void
    {
        $files = [];

        foreach (array_chunk($responseIds, self::CHUNK) as $chunk) {
            foreach (SurveyResponseModel::query()->whereKey($chunk)->get()->groupBy('survey_id') as $surveyId => $responses) {
                $ids = $responses->modelKeys();

                SurveyAnswerModel::query()
                    ->whereIn('response_id', $ids)
                    ->whereNotNull('text_value')
                    ->whereNotIn('question_id', $this->countedTextQuestions($surveys[$surveyId]))
                    // Empty, never null: a null text would no longer count as an answer of «Other»
                    ->update(['text_value' => '']);

                foreach (SurveyAnswerFileModel::query()->whereIn('response_id', $ids)->get() as $file) {
                    $files[] = new StoredAnswerFile($file->id, $file->survey_id, $file->question_id, $file->path, $file->content_type, $file->size, null);
                }
                SurveyAnswerFileModel::query()->whereIn('response_id', $ids)->delete();

                SurveyResponseModel::query()->whereKey($ids)->update([...$values, 'person_removed' => true]);
            }
        }

        if ($files !== []) {
            DB::afterCommit(fn () => $this->discard($files));
        }
    }

    /**
     * Dates and times are kept as text but counted like options.
     *
     * @return list<string>
     */
    public function countedTextQuestions(SurveyModel $survey): array
    {
        $ids = [];
        foreach (SurveyDefinition::fromArray($survey->definition)->questions() as $question) {
            if ($question->type === QuestionType::Date || $question->type === QuestionType::Time) {
                $ids[] = $question->id;
            }
        }

        return $ids;
    }

    /**
     * No answer names these files any more: one that cannot be deleted now goes with the daily
     * surveys:prune-files.
     *
     * @param  list<StoredAnswerFile>  $files
     */
    private function discard(array $files): void
    {
        try {
            $this->files->discard($files);
        } catch (Throwable $exception) {
            Log::warning('surveys: erased answer files wait for the daily sweep', ['files' => count($files), 'exception' => $exception::class]);
        }
    }

    /**
     * Whoever answered could ask for another link on the verified public link once nothing is left
     * of them: a keyed hash of the address keeps them to one answer until the survey closes.
     */
    private function markFor(SurveyModel $survey, SurveyRecipientModel $recipient): ?string
    {
        return $recipient->guest_email !== null && $this->takesAddresses($survey) && $this->guests->answered($recipient)
            ? $this->freeReference($recipient, $recipient->guest_email)
            : null;
    }

    /**
     * @param  array<string, SurveyModel>  $surveys
     */
    private function markAccount(array $surveys, string $userId): void
    {
        $email = UserModel::withTrashed()->whereKey($userId)->whereNull('anonymized_at')->first()?->email;

        if ($email === null) {
            return;
        }

        $answered = SurveyParticipationModel::query()->where('user_id', $userId)->whereIn('survey_id', array_keys(array_filter($surveys, $this->takesAddresses(...))))->pluck('survey_id')->all();

        foreach (SurveyRecipientModel::query()->where('user_id', $userId)->whereIn('survey_id', $answered)->get() as $recipient) {
            SurveyRecipientModel::query()->whereKey($recipient->id)->update(['guest_reference' => $this->freeReference($recipient, $email)]);
        }
    }

    /**
     * Null when somebody else on the survey holds it already (the same address with another
     * "+tag"): one mark is enough, and a survey never holds the same reference twice.
     */
    private function freeReference(SurveyRecipientModel $recipient, #[\SensitiveParameter] string $email): ?string
    {
        $reference = AddressMarks::reference(SurveyId::fromString($recipient->survey_id), $email);

        return SurveyRecipientModel::query()->where('survey_id', $recipient->survey_id)->where('guest_reference', $reference)->whereKeyNot($recipient->id)->exists()
            ? null
            : $reference;
    }

    private function takesAddresses(SurveyModel $survey): bool
    {
        return $survey->status !== SurveyStatus::Closed->value
            && $survey->public_link_enabled
            && $survey->public_link_mode === PublicLinkMode::VerifiedEmail->value;
    }

    /**
     * @param  array<mixed>  $ids
     * @return array<string, SurveyModel>
     */
    private function lock(array $ids): array
    {
        $ids = array_values(array_unique(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', $ids)));
        sort($ids);
        $surveys = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach (SurveyModel::query()->whereKey($chunk)->orderBy('id')->lockForUpdate()->get() as $survey) {
                $surveys[$survey->id] = $survey;
            }
        }

        return $surveys;
    }

    /**
     * @template TModel of SurveyRecipientModel|SurveyResponseModel
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function surveyIdsOf(Builder $query, array $ids): array
    {
        $surveyIds = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach ((clone $query)->whereKey($chunk)->distinct()->pluck('survey_id') as $surveyId) {
                $surveyIds[] = (string) $surveyId;
            }
        }

        return $surveyIds;
    }
}
