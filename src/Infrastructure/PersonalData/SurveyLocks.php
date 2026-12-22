<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\PersonalData;

use Illuminate\Database\Eloquent\Builder;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;

/**
 * Holds the rows of the surveys an erasure changes, all at once and always in the same order: two
 * people who share surveys can be erased at the same time without waiting for each other. Whoever
 * saves a survey or its recipients holds the same row (findForUpdate()).
 */
final readonly class SurveyLocks
{
    private const int CHUNK = 500;

    public function __construct(private GuestRecords $guests) {}

    /**
     * Every survey either source of the module may change for this person. The first source to run
     * holds them for both: what the second one asks for is held already.
     *
     * For an address, the surveys about to open are held too: one may be taking its guests from its
     * activity right now, and nobody could see them here yet.
     *
     * @return array<string, SurveyModel>
     */
    public function person(?string $userId, #[\SensitiveParameter] ?string $email): array
    {
        $ids = [];

        if ($email !== null) {
            $ids = [
                ...array_map(static fn (SurveyRecipientModel $recipient): string => $recipient->survey_id, $this->guests->recipientsWith($email)),
                ...SurveyModel::query()->where('audience_type', AudienceType::Subject->value)->whereNull('opens_at')->pluck('id')->all(),
            ];
        }

        if ($userId !== null) {
            array_push($ids,
                ...SurveyResponseModel::query()->where('user_id', $userId)->pluck('survey_id')->all(),
                ...SurveyRecipientModel::query()
                    ->where('user_id', $userId)
                    ->whereIn('survey_id', SurveyModel::query()->where('status', '!=', SurveyStatus::Closed->value)->select('id'))
                    ->pluck('survey_id')->all(),
                ...self::rejectedWith($userId)->pluck('id')->all(),
            );
        }

        return $this->hold($ids);
    }

    /**
     * The surveys whose reason to be rejected was written by or to this account.
     *
     * @return Builder<SurveyModel>
     */
    public static function rejectedWith(string $userId): Builder
    {
        return SurveyModel::query()
            ->whereNotNull('rejection_reason')
            ->where(static fn (Builder $query): Builder => $query->where('submitted_by', $userId)->orWhere('reviewed_by', $userId));
    }

    /**
     * @param  array<mixed>  $ids
     * @return array<string, SurveyModel>
     */
    public function hold(array $ids): array
    {
        $ids = array_values(array_unique(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', $ids)));
        sort($ids, SORT_STRING);
        $surveys = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            foreach (SurveyModel::query()->whereKey($chunk)->orderBy('id')->lockForUpdate()->get() as $survey) {
                $surveys[$survey->id] = $survey;
            }
        }

        return $surveys;
    }
}
