<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\PeriodTotals;

use App\Application\PeriodTotals\Contracts\PeriodTotalsSourceInterface;
use App\Application\PeriodTotals\DTOs\PeriodTotalDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use Illuminate\Database\Eloquent\Builder;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;

/**
 * How many surveys were answered in a period and how many responses came in, for a yearly report
 * (core#1333, surveys#209).
 *
 * Everything that was really sent and answered counts, unlike in the activity contract (see
 * CountedResponses), because a figure says nothing about anybody: anonymous surveys, those sent to
 * association members, to some roles or to the people of a subject, and the responses of guests,
 * of the public link and of erased accounts.
 *
 * It asks whether the survey was ever sent, not its status now: one changed while open waits for
 * review, and is a draft again if it is rejected, with the responses it had already received.
 */
final readonly class SurveysPeriodTotalsSource implements PeriodTotalsSourceInterface
{
    public const string TYPE = 'surveys.activity';

    public function __construct(private TimezoneServiceInterface $timezone) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return __('surveys::messages.period_totals.label');
    }

    public function totals(ActivityPeriod $period): array
    {
        return [
            new PeriodTotalDTO(
                'answered_surveys',
                __('surveys::messages.period_totals.answered_surveys'),
                $this->responses($period)->distinct()->count('survey_id'),
            ),
            new PeriodTotalDTO(
                'responses',
                __('surveys::messages.period_totals.responses'),
                $this->responses($period)->count(),
            ),
        ];
    }

    /**
     * A response keeps the day people saw when it was sent and no time (AnonymitySchemaTest), so
     * days are compared with days, never with the instants of the period.
     *
     * @return Builder<SurveyResponseModel>
     */
    private function responses(ActivityPeriod $period): Builder
    {
        return SurveyResponseModel::query()
            ->whereIn('survey_id', SurveyModel::query()->whereNotNull('opens_at')->select('id'))
            ->where('submitted_on', '>=', $this->timezone->toDisplay($period->start)->format('Y-m-d'))
            ->where('submitted_on', '<', $this->timezone->toDisplay($period->end)->format('Y-m-d'));
    }
}
