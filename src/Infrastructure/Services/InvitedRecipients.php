<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Services;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;

/**
 * Who a survey's invitation can reach, the one rule the sender and the organizer's count share:
 * an account still there (not anonymized, deactivated or a bot) or a guest with an address and
 * a personal link. Anything else is never claimed, so it never counts as told nor as pending.
 */
final class InvitedRecipients
{
    /**
     * @param  Builder<SurveyRecipientModel>  $recipients
     * @return Builder<SurveyRecipientModel>
     */
    public static function reachable(Builder $recipients): Builder
    {
        return $recipients->where(static fn (Builder $query): Builder => $query
            ->where(static fn (Builder $accounts): Builder => $accounts
                ->whereNotNull('user_id')
                ->whereIn('user_id', UserModel::query()->whereNull('anonymized_at')->select('id')))
            ->orWhere(static fn (Builder $guests): Builder => $guests
                ->whereNull('user_id')
                ->whereNotNull('guest_email')
                ->whereNotNull('token')));
    }

    /**
     * How many of each survey's audience the opening's invitation went to, only for the surveys
     * whose whole audience has been sent it: while anybody it can reach is still waiting (or
     * nobody was told at all), the number would be wrong, so the survey is left out.
     *
     * @param  list<string>  $surveyIds
     * @return array<string, int>
     */
    public function told(array $surveyIds): array
    {
        if ($surveyIds === []) {
            return [];
        }

        $rows = self::reachable(SurveyRecipientModel::query()
            ->whereIn('survey_id', $surveyIds)
            ->where('source', SurveyRecipientModel::SOURCE_AUDIENCE))
            ->groupBy('survey_id')
            ->selectRaw('survey_id, count(*) as reachable, count(notified_at) as told')
            ->toBase()
            ->get();

        $told = [];
        foreach ($rows as $row) {
            $reachable = (int) $row->reachable;
            if ($reachable > 0 && (int) $row->told === $reachable) {
                $told[(string) $row->survey_id] = $reachable;
            }
        }

        return $told;
    }
}
