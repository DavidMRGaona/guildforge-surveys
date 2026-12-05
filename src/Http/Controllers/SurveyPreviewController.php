<?php

declare(strict_types=1);

namespace Modules\Surveys\Http\Controllers;

use App\Application\Seo\DTOs\SeoPageDTO;
use App\Application\Seo\Services\SeoMetadataFactoryInterface;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Surveys\Application\Services\AvailabilitySlotFormatter;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Application\Services\SurveyManagerGate;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Exceptions\InvalidSubmissionException;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\SubjectSnapshot;
use Modules\Surveys\Domain\ValueObjects\Submission\QuizScore;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Http\Support\IncomingAnswerFiles;
use Modules\Surveys\Http\Support\QuizFeedbackPayload;
use Modules\Surveys\Http\Support\RespondSurveyPayload;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;

/**
 * The survey as whoever answers it will see it, with what is saved, in any state: for whoever
 * may see it in the panel or manage its subject on the site. Sending checks the answers with
 * the rules of a real response and keeps nothing: no response, participation, file, notice or
 * change of state, and no guest's link is used up.
 */
final class SurveyPreviewController extends Controller
{
    public function __construct(
        private readonly SurveyRepositoryInterface $surveys,
        private readonly SurveyManagerGate $gate,
        private readonly SubmissionService $submissions,
        private readonly SeoMetadataFactoryInterface $seo,
        private readonly RespondSurveyPayload $payload,
        private readonly AvailabilitySlotFormatter $slots,
    ) {}

    public function show(Request $request, string $survey): Response
    {
        $found = $this->allowed($request, $survey);
        $props = [
            'preview' => true,
            'state' => SubmissionService::STATE_OPEN,
            'result' => $this->flashed(RespondController::RESULT_KEY, $found),
            'seo' => $this->seo->forPage(new SeoPageDTO(title: $found->title(), noindex: true))->toArray(),
            'survey' => $this->payload->survey($found),
            'definition' => $this->slots->presentDefinition($found->definition()->withoutAnswers()),
            'submitUrl' => route('surveys.preview.check', $survey),
        ];
        $subject = $found->subject();
        if ($subject instanceof SubjectSnapshot) {
            $props['subject'] = $this->payload->subject($subject);
        }
        $quiz = $this->flashed(RespondController::QUIZ_KEY, $found);
        if (is_array($quiz)) {
            $props['quiz'] = $quiz;
        }

        return Inertia::render('Surveys/Respond', $props);
    }

    public function check(Request $request, string $survey): RedirectResponse
    {
        $found = $this->allowed($request, $survey);
        $answers = $request->input('answers', []);

        try {
            $score = $this->submissions->check($found, is_array($answers) ? $answers : [], IncomingAnswerFiles::from($request));
        } catch (InvalidSubmissionException $exception) {
            $errors = [];
            foreach ($exception->errors as $questionId => $key) {
                $errors["answers.{$questionId}"] = __("surveys::messages.submission_errors.{$key}");
            }

            return back()->withErrors($errors)->withInput();
        }

        $redirect = redirect()->route('surveys.preview', $survey)
            ->with(RespondController::RESULT_KEY, 'submitted')
            ->with(RespondController::RESULT_SURVEY_KEY, $found->id()->value);

        return $score instanceof QuizScore
            ? $redirect->with(RespondController::QUIZ_KEY, QuizFeedbackPayload::for($found->definition(), $score))
            : $redirect;
    }

    /**
     * Whoever may see the survey in the panel (managing, results or moderation: the read-only
     * page already shows its questions) or manage its subject on the site, as the editor asks.
     */
    private function allowed(Request $request, string $survey): Survey
    {
        $found = $this->surveys->find(SurveyId::fromString($survey));
        abort_unless($found instanceof Survey, 404);

        $user = $request->user();
        abort_unless($user instanceof Authenticatable, 403);
        $model = SurveyModel::query()->find($found->id()->value);
        $allowed = ($model instanceof SurveyModel && Gate::forUser($user)->allows('view', $model))
            || $this->gate->canManage((string) $user->getAuthIdentifier(), $found);
        abort_unless($allowed, 403);

        return $found;
    }

    /** A value flashed by the preview of this very survey, never one left by another page. */
    private function flashed(string $key, Survey $survey): mixed
    {
        return session(RespondController::RESULT_SURVEY_KEY) === $survey->id()->value ? session($key) : null;
    }
}
