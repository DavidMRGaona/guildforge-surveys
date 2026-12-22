<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\PersonalData;

use Illuminate\Database\Eloquent\Builder;
use Modules\Surveys\Domain\Services\GuestName;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;

/**
 * Takes away the names that are an address, kept before the module looked at them (GuestName). A
 * response found by that name points at its guest first, so it is still theirs without it.
 */
final readonly class AddressNames
{
    public function __construct(private GuestRecords $guests) {}

    /**
     * @return list<string>
     */
    public function surveyIds(): array
    {
        $ids = [];
        foreach ([$this->named(SurveyRecipientModel::query()), $this->named(SurveyResponseModel::query())] as $query) {
            foreach ($query->select(['survey_id', 'guest_name'])->distinct()->toBase()->get() as $row) {
                if (GuestName::isAddress((string) $row->guest_name)) {
                    $ids[] = (string) $row->survey_id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * With the survey's row held.
     */
    public function forget(string $surveyId): void
    {
        $isAddress = static fn (SurveyRecipientModel|SurveyResponseModel $row): bool => GuestName::isAddress((string) $row->guest_name);
        $recipients = array_values($this->named(SurveyRecipientModel::query())->where('survey_id', $surveyId)->get()->filter($isAddress)->all());

        foreach ($this->guests->responsesOf($recipients) as $recipientId => $response) {
            SurveyResponseModel::query()->whereKey($response->id)->update(['recipient_id' => $recipientId]);
        }

        foreach ($this->named(SurveyResponseModel::query())->where('survey_id', $surveyId)->get()->filter($isAddress) as $response) {
            // Only a link of one's own gives a response a name. Those from before `verified` may not say
            // so, and without either the daily run would never find them
            SurveyResponseModel::query()->whereKey($response->id)->update(['guest_name' => null, 'verified' => true]);
        }

        foreach ($recipients as $recipient) {
            SurveyRecipientModel::query()->whereKey($recipient->id)->update(['guest_name' => null]);
        }
    }

    /**
     * @template TModel of SurveyRecipientModel|SurveyResponseModel
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function named(Builder $query): Builder
    {
        return $query->whereNull('user_id')->whereLike('guest_name', '%@%');
    }
}
