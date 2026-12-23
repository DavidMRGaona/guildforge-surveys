<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Mail;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Surveys\Application\Services\SurveyManagerGate;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyParticipationModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Notifications\SurveyMailSubjects;

/**
 * What the surveys somebody muted are called now (core#1229), open or not: for the accounts it was
 * sent to or that answered it, whoever created it or sent it for review, whoever manages its subject
 * and whoever sees the surveys in the panel.
 */
final readonly class SurveyMailSubjectTitleSource implements MailSubjectTitleSourceInterface
{
    public function __construct(
        private SurveyManagerGate $gate,
    ) {}

    public function type(): string
    {
        return SurveyMailSubjects::SURVEY;
    }

    public function titles(array $ids, Authenticatable $account): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));

        if ($ids === [] || ! $account instanceof UserModel) {
            return [];
        }

        $surveys = SurveyModel::query()->whereKey($ids)->get(['id', 'title', 'created_by', 'submitted_by', 'subject_type', 'subject_id']);
        $readsAll = Gate::forUser($account)->allows('viewAny', SurveyModel::class);
        $asked = $readsAll ? [] : $this->askedOf($account->id, $ids);
        /** @var array<string, bool> $manages by subject, asked once each */
        $manages = [];
        $titles = [];

        foreach ($surveys as $survey) {
            if ($readsAll || isset($asked[$survey->id]) || in_array($account->id, [$survey->created_by, $survey->submitted_by], true)
                || $this->managesSubject($account->id, $survey, $manages)) {
                $titles[$survey->id] = $survey->title;
            }
        }

        return $titles;
    }

    /**
     * The surveys sent to the account, or answered by it through the public link.
     *
     * @param  list<string>  $ids
     * @return array<string, true>
     */
    private function askedOf(string $userId, array $ids): array
    {
        $sent = SurveyRecipientModel::query()->where('user_id', $userId)->whereIn('survey_id', $ids)->pluck('survey_id')->all();
        $answered = SurveyParticipationModel::query()->where('user_id', $userId)->whereIn('survey_id', $ids)->pluck('survey_id')->all();

        return array_fill_keys(array_map(strval(...), [...$sent, ...$answered]), true);
    }

    /**
     * Asked to the module of the subject, so only for the surveys nothing else lets them read.
     *
     * @param  array<string, bool>  $manages
     */
    private function managesSubject(string $userId, SurveyModel $survey, array &$manages): bool
    {
        if ($survey->subject_type === null || $survey->subject_id === null) {
            return false;
        }

        return $manages[$survey->subject_type.':'.$survey->subject_id] ??= $this->gate->canManageSubject($userId, $survey->subject_type, $survey->subject_id);
    }
}
