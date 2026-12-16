<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Surveys\Domain\Enums\SurveyStatus;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyParticipationModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;

/**
 * Which surveys an account may answer, as queries over many surveys at once. It is the rule of
 * the answering page (SubmissionService::stateFor() finding them open for an account) written
 * for lists: the profile's pending surveys and the site search ask it, never a rule of their own.
 */
final readonly class AnswerableSurveys
{
    public function __construct(private TimezoneServiceInterface $timezone) {}

    /**
     * Open and before the closing date, as Survey::isAcceptingResponses(): a survey waiting for
     * review, a draft or a closed one takes no responses, and the date decides when the
     * scheduled close runs late.
     *
     * @return Builder<SurveyModel>
     */
    public function takingResponses(DateTimeImmutable $now): Builder
    {
        return SurveyModel::query()
            ->where('status', SurveyStatus::Open->value)
            ->where(fn (Builder $query): Builder => $query->whereNull('closes_at')->orWhere('closes_at', '>', $this->timezone->toStorage($now)));
    }

    /**
     * Taking responses and sent to some account when it opened. Guests and the public link answer
     * through links of their own, never through an account.
     *
     * @return Builder<SurveyModel>
     */
    public function sentToAccounts(DateTimeImmutable $now): Builder
    {
        return $this->takingResponses($now)
            ->whereIn('id', SurveyRecipientModel::query()->whereNotNull('user_id')->select('survey_id'));
    }

    /**
     * Taking responses, sent to this account when it opened (the audience is fixed then) and not
     * answered by it yet: each account answers a survey once.
     *
     * @return Builder<SurveyModel>
     */
    public function pendingFor(string $userId, DateTimeImmutable $now): Builder
    {
        return $this->takingResponses($now)
            ->whereIn('id', SurveyRecipientModel::query()->where('user_id', $userId)->select('survey_id'))
            ->whereNotIn('id', SurveyParticipationModel::query()->where('user_id', $userId)->select('survey_id'));
    }
}
