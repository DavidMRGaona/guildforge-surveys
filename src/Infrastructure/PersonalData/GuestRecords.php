<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Modules\Surveys\Application\Services\AddressMarks;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyParticipationModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;

/**
 * What the module keeps of whoever has no account: found by their address and, from there, by the
 * recipient their named response points at. A response to an anonymous survey is never looked for.
 */
final class GuestRecords
{
    /**
     * The surveys an address was sent, or asked a link for. While a survey is open its addresses are
     * encrypted, so they are compared one by one; once closed only their fingerprints are left. An
     * address that cannot be decrypted fails the whole call: it could be the one asked for.
     *
     * @return list<SurveyRecipientModel>
     *
     * @throws DecryptException
     */
    public function recipientsWith(#[\SensitiveParameter] string $email): array
    {
        $found = [];

        foreach (SurveyRecipientModel::query()->whereNull('user_id')->whereNotNull('guest_email')->lazyById() as $recipient) {
            if (PersonalDataSubject::normaliseEmail((string) $recipient->guest_email) === $email) {
                $found[] = $recipient;
            }
        }

        $fingerprints = SurveyRecipientModel::query()
            ->whereNull('user_id')
            ->whereNotNull('email_fingerprint')
            ->distinct()
            ->pluck('survey_id')
            ->map(static fn (mixed $surveyId): string => AddressMarks::fingerprint((string) $surveyId, $email));

        foreach ($fingerprints->chunk(500) as $chunk) {
            array_push($found, ...SurveyRecipientModel::query()->whereNull('user_id')->whereIn('email_fingerprint', $chunk->values()->all())->get()->all());
        }

        return $found;
    }

    /**
     * Their responses to named surveys, by recipient.
     *
     * @param  list<SurveyRecipientModel>  $recipients
     * @return array<string, SurveyResponseModel>
     */
    public function responsesOf(array $recipients): array
    {
        $responses = [];
        $ids = array_map(static fn (SurveyRecipientModel $recipient): string => $recipient->id, $recipients);

        foreach (array_chunk($ids, 500) as $chunk) {
            foreach (SurveyResponseModel::query()->whereIn('recipient_id', $chunk)->get() as $response) {
                $responses[(string) $response->recipient_id] = $response;
            }
        }

        foreach ($recipients as $recipient) {
            $response = isset($responses[$recipient->id]) ? null : $this->responseByName($recipient);

            if ($response instanceof SurveyResponseModel) {
                $responses[$recipient->id] = $response;
            }
        }

        return $responses;
    }

    public function answered(SurveyRecipientModel $recipient): bool
    {
        return $recipient->token_hash !== null
            && SurveyParticipationModel::query()->where('survey_id', $recipient->survey_id)->where('token_hash', $recipient->token_hash)->exists();
    }

    /**
     * A response sent before it pointed at its recipient has the name alone: it is theirs only when
     * nobody else of that name answered. Otherwise it waits for the retention period.
     */
    private function responseByName(SurveyRecipientModel $recipient): ?SurveyResponseModel
    {
        if ($recipient->guest_name === null || ! $this->answered($recipient) || ! SurveyModel::query()->whereKey($recipient->survey_id)->where('anonymous', false)->exists()) {
            return null;
        }

        $namesakes = SurveyRecipientModel::query()
            ->where('survey_id', $recipient->survey_id)
            ->where('guest_name', $recipient->guest_name)
            ->whereKeyNot($recipient->id)
            ->whereIn('token_hash', SurveyParticipationModel::query()->where('survey_id', $recipient->survey_id)->whereNotNull('token_hash')->select('token_hash'))
            ->exists();
        $responses = SurveyResponseModel::query()
            ->where('survey_id', $recipient->survey_id)
            ->where('guest_name', $recipient->guest_name)
            ->where(static fn (Builder $query): Builder => $query->whereNull('user_id')->whereNull('recipient_id'))
            ->limit(2)
            ->get();

        return ! $namesakes && $responses->count() === 1 ? $responses->first() : null;
    }
}
