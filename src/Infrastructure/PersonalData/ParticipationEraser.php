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
 * go once the change commits. The surveys are locked first (SurveyLocks): a response on its way
 * holds the same lock, so it is seen here or refused there.
 */
final readonly class ParticipationEraser
{
    private const int CHUNK = 500;

    public function __construct(
        private GuestRecords $guests,
        private SurveyLocks $locks,
        private AnswerFileStoreInterface $files,
    ) {}

    /**
     * A person in every way the module knows them: as the guest of an address, as an account, or both.
     * Whoever has the address is looked for again once everything is held.
     */
    public function person(?string $userId, #[\SensitiveParameter] ?string $email): void
    {
        DB::transaction(function () use ($userId, $email): void {
            $surveys = $this->locks->person($userId, $email);

            if ($email !== null) {
                $this->eraseGuests($surveys, array_map(static fn (SurveyRecipientModel $recipient): string => $recipient->id, $this->guests->recipientsWith($email)), []);
            }

            if ($userId !== null) {
                $this->eraseAccount($surveys, $userId);
            }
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
        DB::transaction(fn () => $this->eraseGuests([], $recipientIds, $responseIds));
    }

    /**
     * @param  array<string, SurveyModel>  $surveys  the ones held already
     * @param  list<string>  $recipientIds
     * @param  list<string>  $responseIds
     */
    private function eraseGuests(array $surveys, array $recipientIds, array $responseIds): void
    {
        $surveys = $this->withTheRest($surveys, [
            ...$this->surveyIdsOf(SurveyRecipientModel::query(), $recipientIds),
            ...$this->surveyIdsOf(SurveyResponseModel::query(), $responseIds),
        ]);

        // Read again under the locks: the survey may have closed meanwhile
        $recipients = [];
        foreach (array_chunk($recipientIds, self::CHUNK) as $chunk) {
            array_push($recipients, ...SurveyRecipientModel::query()->whereNull('user_id')->whereKey($chunk)->get()->all());
        }

        $own = array_map(static fn (SurveyResponseModel $response): string => $response->id, array_values($this->guests->responsesOf($recipients)));
        $this->strip($surveys, array_values(array_unique([...$own, ...$responseIds])), __('surveys::personal_data.anonymous_guest'));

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
    }

    /**
     * An account keeps its id on what it got and answered: it names nobody once the core has
     * anonymized the account.
     *
     * @param  array<string, SurveyModel>  $surveys  the ones held already
     */
    private function eraseAccount(array $surveys, string $userId): void
    {
        $surveys = $this->withTheRest($surveys, SurveyResponseModel::query()->where('user_id', $userId)->pluck('survey_id')->all());

        $this->strip($surveys, array_values(SurveyResponseModel::query()->where('user_id', $userId)->pluck('id')->all()), null);
        $this->markAccount($surveys, $userId);
    }

    /**
     * A survey nobody could see before the locks were taken (made and opened that very moment).
     *
     * @param  array<string, SurveyModel>  $held
     * @param  array<mixed>  $ids
     * @return array<string, SurveyModel>
     */
    private function withTheRest(array $held, array $ids): array
    {
        $rest = array_diff($ids, array_keys($held));

        return $rest === [] ? $held : $held + $this->locks->hold($rest);
    }

    /**
     * @param  array<string, SurveyModel>  $surveys
     * @param  list<string>  $responseIds
     * @param  string|null  $name  what stands where there was a name. Nobody gets one where there was none
     */
    private function strip(array $surveys, array $responseIds, ?string $name): void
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

                SurveyResponseModel::query()->whereKey($ids)->whereNotNull('guest_name')->update(['guest_name' => $name]);
                SurveyResponseModel::query()->whereKey($ids)->update(['recipient_id' => null, 'person_removed' => true]);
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
     * of them: a keyed hash of the address keeps them to one answer while the survey may take
     * answers. An address that cannot be read leaves none, and never keeps its guest here.
     */
    private function markFor(SurveyModel $survey, SurveyRecipientModel $recipient): ?string
    {
        $email = $this->takesAddresses($survey) && $this->guests->answered($recipient) ? $recipient->readableEmail() : null;

        return $email === null ? null : $this->freeReference($recipient, $email);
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

    /**
     * Not once it closed or its closing date passed. One waiting for review or rejected may open
     * again, so it leaves marks as well; GuestAnonymizer takes them if it never does.
     */
    private function takesAddresses(SurveyModel $survey): bool
    {
        return $survey->status !== SurveyStatus::Closed->value
            && ($survey->closes_at === null || $survey->closes_at->isFuture())
            && $survey->public_link_enabled
            && $survey->public_link_mode === PublicLinkMode::VerifiedEmail->value;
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
