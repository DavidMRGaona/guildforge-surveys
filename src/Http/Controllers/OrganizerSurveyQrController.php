<?php

declare(strict_types=1);

namespace Modules\Surveys\Http\Controllers;

use App\Application\QrCodes\Enums\QrCodeFormat;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Surveys\Application\Services\SurveyQrCodes;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\SurveyId;

/**
 * The QR code of a survey for whoever manages its subject, to show on the phone at the end of a
 * game or to print (surveys#175). It carries the address they already copy, so it opens no new
 * way in; asked live on every request, and only while the survey takes responses.
 */
final class OrganizerSurveyQrController extends Controller
{
    /** A PNG big enough for a poster; the SVG scales to anything */
    private const int PNG_SIZE = 1024;

    public function __construct(
        private readonly SurveyQrCodes $codes,
        private readonly SurveyRepositoryInterface $surveys,
    ) {}

    public function __invoke(Request $request, string $survey): Response
    {
        $format = QrCodeFormat::tryFrom((string) $request->query('formato', QrCodeFormat::Svg->value));
        abort_unless($format instanceof QrCodeFormat, 404);

        $id = SurveyId::fromString($survey);
        try {
            $url = $this->codes->organizerUrl($id, (string) $request->user()?->getAuthIdentifier());
        } catch (ModelNotFoundException) {
            abort(404);
        } catch (AuthorizationException) {
            abort(403);
        }

        abort_if($url === null, 404);

        $size = $format === QrCodeFormat::Png ? self::PNG_SIZE : SurveyQrCodes::SVG_SIZE;
        $image = $this->codes->render($url, $format, $size);
        $headers = [
            'Content-Type' => $image->mimeType(),
            // Drawn for this person and this moment: a renewed or closed survey must not linger
            'Cache-Control' => 'no-store, private',
        ];

        if ($format === QrCodeFormat::Png) {
            $name = $this->codes->fileName($this->surveys->findOrFail($id)->title(), $image, $size);
            $headers['Content-Disposition'] = 'attachment; filename="'.$name.'"';
        }

        return new Response($image->contents, 200, $headers);
    }
}
