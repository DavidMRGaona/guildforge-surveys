<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\PersonalData;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Enums\RetentionUnit;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Surveys\Application\Services\AddressMarks;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerFileModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;
use Throwable;

/**
 * Guests lose their data once the site's period has passed since their survey ended. The period is
 * read on every run: switched off, no guest is touched; unreadable, nothing is. Each survey goes in
 * its own transaction, looked at again under its lock, and one that fails is logged by its id
 * without stopping the rest.
 *
 * A survey ends when it closes, or on its closing date when nothing closed it (one left waiting for
 * review, or rejected after it opened). One without a closing date never ends, so each of its guests
 * has a year of their own, from the last time they were written to or answered, and then the period.
 */
final readonly class GuestAnonymizer
{
    public const int YEARS_WITHOUT_NEWS_UNTIL_OVER = 1;

    public function __construct(
        private RetentionPolicyInterface $retention,
        private TimezoneServiceInterface $timezone,
        private GuestRecords $guests,
        private ParticipationEraser $eraser,
        private AddressNames $names,
    ) {}

    /**
     * @return int how many guests were anonymized
     */
    public function run(): int
    {
        try {
            $period = $this->retention->guestAnonymization();
        } catch (RetentionPolicyUnavailableException) {
            // The reader has already warned about it, once a day
            return 0;
        }

        // Neither is the guests' data the period speaks of: an address was never meant to be kept as a
        // name, and a mark is what is left of somebody already erased
        $this->eachSurvey($this->names->surveyIds(), function (SurveyModel $survey): void {
            $this->names->forget($survey->id);
        });

        // Days are the ones people see
        $today = $this->timezone->toDisplay(now());
        $anonymized = $period instanceof RetentionPeriod ? $this->anonymizeAll($period->before($today)) : 0;

        // Kept for ever, guests give no period to wait for
        $cutoff = $period instanceof RetentionPeriod ? $period->before($today) : now()->toDateTimeImmutable();
        $this->eachSurvey(array_values($this->marks()->distinct()->pluck('survey_id')->all()), function (SurveyModel $survey) use ($cutoff): void {
            $this->forgetMarks($survey, $cutoff);
        });

        return $anonymized;
    }

    private function anonymizeAll(DateTimeImmutable $cutoff): int
    {
        $anonymized = 0;

        $ids = SurveyModel::query()
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('id', $this->pendingRecipients()->select('survey_id'))
                ->orWhere(fn (Builder $named): Builder => $named
                    ->where('anonymous', false)
                    ->where(fn (Builder $either): Builder => $either
                        ->whereIn('id', $this->pendingResponses()->select('survey_id'))
                        ->orWhereIn('id', $this->unfinishedResponses()->select('survey_id')))))
            ->pluck('id')->all();

        $this->eachSurvey(array_values($ids), function (SurveyModel $survey) use ($cutoff, &$anonymized): void {
            $anonymized += $this->anonymize($survey, $cutoff);
        });

        if ($anonymized > 0) {
            Log::info('surveys: guests anonymized', ['anonymized' => $anonymized]);
        }

        return $anonymized;
    }

    /**
     * Each survey in its own transaction, read once its row is held.
     *
     * @param  list<string>  $ids
     * @param  Closure(SurveyModel): void  $change
     */
    private function eachSurvey(array $ids, Closure $change): void
    {
        foreach ($ids as $id) {
            try {
                DB::transaction(static function () use ($id, $change): void {
                    $survey = SurveyModel::query()->whereKey($id)->lockForUpdate()->first();

                    if ($survey instanceof SurveyModel) {
                        $change($survey);
                    }
                });
            } catch (Throwable $exception) {
                Log::warning('surveys: guests could not be anonymized', ['survey_id' => $id, 'exception' => $exception::class]);
            }
        }
    }

    private function anonymize(SurveyModel $survey, DateTimeImmutable $cutoff): int
    {
        $this->finish($survey);
        $endedAt = $this->endedAt($survey);

        if ($endedAt instanceof DateTimeImmutable && $endedAt > $cutoff) {
            return 0;
        }

        $recipients = array_values($this->pendingRecipients()->where('survey_id', $survey->id)->get()->all());
        $responses = $this->guests->responsesOf($recipients);
        // The ones none of those recipients leads to: sent before they pointed at one
        $loose = $survey->anonymous ? [] : array_values($this->pendingResponses()
            ->where('survey_id', $survey->id)
            ->whereKeyNot(array_map(static fn (SurveyResponseModel $response): string => $response->id, array_values($responses)))
            ->get()->all());

        if (! $endedAt instanceof DateTimeImmutable) {
            $since = $this->aYearBefore($cutoff);
            $recipients = array_values(array_filter(
                $recipients,
                fn (SurveyRecipientModel $recipient): bool => $this->lastNewsOf($survey, $recipient, $responses[$recipient->id] ?? null) <= $since,
            ));
            $loose = array_values(array_filter($loose, fn (SurveyResponseModel $response): bool => $this->endOfDay($response) <= $since));
        }

        if ($recipients === [] && $loose === []) {
            return 0;
        }

        $this->eraser->guests($this->idsOf($recipients), $this->idsOf($loose));

        return max(count($recipients), count($loose));
    }

    /**
     * The marks that keep erased addresses to one answer go with a survey that ended and nobody
     * closed. Without a closing date they stay while it is open, and in one waiting for review or
     * rejected for as long as its guests would.
     */
    private function forgetMarks(SurveyModel $survey, DateTimeImmutable $cutoff): void
    {
        $endedAt = $this->endedAt($survey);

        if ($endedAt instanceof DateTimeImmutable ? $endedAt > $cutoff : $survey->status === SurveyStatus::Open->value) {
            return;
        }

        $since = $this->aYearBefore($cutoff);
        foreach ($this->marks()->where('survey_id', $survey->id)->get() as $recipient) {
            if ($endedAt instanceof DateTimeImmutable || $this->lastNewsOf($survey, $recipient, null) <= $since) {
                SurveyRecipientModel::query()->whereKey($recipient->id)->update(['guest_reference' => null]);
            }
        }
    }

    private function aYearBefore(DateTimeImmutable $moment): DateTimeImmutable
    {
        return new RetentionPeriod(self::YEARS_WITHOUT_NEWS_UNTIL_OVER, RetentionUnit::Years)->before($moment);
    }

    /**
     * A response whose person was already taken away and still holds something of them is cleaned
     * again at once: being marked as done never vouches for what is in it.
     */
    private function finish(SurveyModel $survey): void
    {
        if ($survey->anonymous) {
            return;
        }

        $counted = $this->eraser->countedTextQuestions($survey);
        $left = $this->unfinishedResponses($counted)->where('survey_id', $survey->id)->get()->all();

        if ($left !== []) {
            $this->eraser->guests([], $this->idsOf(array_values($left)));
        }
    }

    /**
     * @param  list<SurveyRecipientModel|SurveyResponseModel>  $rows
     * @return list<string>
     */
    private function idsOf(array $rows): array
    {
        return array_map(static fn (SurveyRecipientModel|SurveyResponseModel $row): string => $row->id, $rows);
    }

    /**
     * Null for a survey nothing says when will end.
     */
    private function endedAt(SurveyModel $survey): ?DateTimeImmutable
    {
        $end = $survey->status === SurveyStatus::Closed->value
            ? $survey->closed_at ?? $survey->closes_at ?? $survey->updated_at
            : $survey->closes_at;

        return $end?->toDateTimeImmutable();
    }

    private function lastNewsOf(SurveyModel $survey, SurveyRecipientModel $recipient, ?SurveyResponseModel $response): DateTimeImmutable
    {
        $moments = array_filter([
            $recipient->notified_at?->toDateTimeImmutable(),
            $recipient->reminded_at?->toDateTimeImmutable(),
            $survey->opens_at?->toDateTimeImmutable(),
            $response instanceof SurveyResponseModel ? $this->endOfDay($response) : null,
        ]);

        return $moments === [] ? now()->toDateTimeImmutable() : max($moments);
    }

    /**
     * A response keeps its day alone.
     */
    private function endOfDay(SurveyResponseModel $response): DateTimeImmutable
    {
        return $this->timezone->displayDayRange($response->submitted_on->format('Y-m-d'))[1];
    }

    /**
     * References that are all that is left of a guest or that an erased account left. The same kind
     * of reference with an address beside it is a guest of the public link.
     *
     * @return Builder<SurveyRecipientModel>
     */
    private function marks(): Builder
    {
        return SurveyRecipientModel::query()
            ->whereLike('guest_reference', AddressMarks::REFERENCE_PREFIX.'%')
            ->whereNull('guest_name')
            ->whereNull('guest_email')
            ->whereNull('token_hash');
    }

    /**
     * A mark alone is not one: it has an end of its own (forgetMarks()).
     *
     * @return Builder<SurveyRecipientModel>
     */
    private function pendingRecipients(): Builder
    {
        return SurveyRecipientModel::query()->whereNull('user_id')->where(static fn (Builder $query): Builder => $query
            ->whereNotNull('guest_name')
            ->orWhereNotNull('guest_email')
            ->orWhereNotNull('token')
            ->orWhereNotNull('token_hash')
            ->orWhereNotNull('email_fingerprint')
            ->orWhere(static fn (Builder $reference): Builder => $reference
                ->whereNotNull('guest_reference')
                ->whereNotLike('guest_reference', AddressMarks::REFERENCE_PREFIX.'%')));
    }

    /**
     * Named responses somebody without an account sent through a link of their own. The open public
     * link's come from nobody known.
     *
     * @return Builder<SurveyResponseModel>
     */
    private function pendingResponses(): Builder
    {
        return SurveyResponseModel::query()
            ->whereNull('user_id')
            ->where('person_removed', false)
            ->where(static fn (Builder $query): Builder => $query->whereNotNull('guest_name')->orWhere('verified', true));
    }

    /**
     * Marked as done, with a name, a recipient, a text or a file still there. Dates and times are
     * texts that stay, so their questions are left out where the survey is known.
     *
     * @param  list<string>  $countedQuestions
     * @return Builder<SurveyResponseModel>
     */
    private function unfinishedResponses(array $countedQuestions = []): Builder
    {
        return SurveyResponseModel::query()
            ->whereNull('user_id')
            ->where('person_removed', true)
            ->where(static fn (Builder $query): Builder => $query
                ->where('guest_name', '!=', __('surveys::personal_data.anonymous_guest'))
                ->orWhereNotNull('recipient_id')
                ->orWhereIn('id', SurveyAnswerFileModel::query()->select('response_id'))
                ->orWhereIn('id', SurveyAnswerModel::query()->where('text_value', '!=', '')->whereNotIn('question_id', $countedQuestions)->select('response_id')));
    }
}
