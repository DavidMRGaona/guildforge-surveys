<?php

declare(strict_types=1);

namespace Modules\Surveys\Http\Controllers;

use App\Application\QrCodes\Enums\QrCodeFormat;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Http\Controllers\Controller;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Modules\Surveys\Application\Services\SurveyQrCodes;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\QrPrintPaper;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;

/**
 * A sheet to print a survey's QR code (surveys#178): the site's name, the survey's title, the
 * code, its closing date and the short address for whoever cannot scan. The browser prints it
 * or saves it as PDF. The panel's sheet carries the address the panel shares and the organizer's
 * the one they copy, each behind its own check, as the code itself.
 */
final class SurveyQrPrintController extends Controller
{
    public function __construct(
        private readonly SurveyQrCodes $codes,
        private readonly SurveyRepositoryInterface $surveys,
        private readonly SiteBrandingServiceInterface $branding,
        private readonly TimezoneServiceInterface $timezone,
    ) {}

    /**
     * For whoever may see the survey in the panel.
     */
    public function panel(string $survey, string $paper): Response
    {
        $record = SurveyModel::query()->find($survey);
        abort_unless($record instanceof SurveyModel, 404);
        Gate::authorize('view', $record);

        $id = SurveyId::fromString($survey);

        return $this->sheet($id, $this->codes->shareUrl($id), QrPrintPaper::from($paper), 'surveys.qr.print');
    }

    /**
     * For whoever manages the survey's subject now.
     */
    public function organizer(Request $request, string $survey, string $paper): Response
    {
        $id = SurveyId::fromString($survey);
        try {
            $url = $this->codes->organizerUrl($id, (string) $request->user()?->getAuthIdentifier());
        } catch (ModelNotFoundException) {
            abort(404);
        } catch (AuthorizationException) {
            abort(403);
        }

        return $this->sheet($id, $url, QrPrintPaper::from($paper), 'surveys.manage.qr.print');
    }

    /**
     * @param  string  $route  the route of this sheet, so the toolbar switches paper on it
     */
    private function sheet(SurveyId $id, ?string $url, QrPrintPaper $paper, string $route): Response
    {
        $survey = $this->surveys->find($id);
        abort_if($url === null || ! $survey instanceof Survey, 404);

        $closesAt = $survey->closesAt();

        return response()
            ->view('surveys::qr-print', [
                'surveyId' => $id->value,
                'paper' => $paper,
                'papers' => QrPrintPaper::cases(),
                'route' => $route,
                'siteName' => $this->branding->siteName(),
                'title' => $survey->title(),
                'closesAt' => $closesAt instanceof DateTimeImmutable ? $this->timezone->format($closesAt) : null,
                'code' => $this->codes->render($url, QrCodeFormat::Svg)->dataUri(),
                'shortUrl' => (string) preg_replace('#^https?://#', '', $url),
            ])
            // Drawn for this person and this moment: a renewed or closed survey must not linger
            ->header('Cache-Control', 'no-store, private');
    }
}
