<?php

declare(strict_types=1);

namespace Modules\Surveys\Application\Services;

use App\Application\QrCodes\DTOs\QrCodeOptionsDTO;
use App\Application\QrCodes\DTOs\RenderedQrCodeDTO;
use App\Application\QrCodes\Enums\QrCodeErrorCorrection;
use App\Application\QrCodes\Enums\QrCodeFormat;
use App\Application\QrCodes\Services\QrCodeRendererInterface;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Surveys\Application\DTOs\PublicLinkDTO;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\SurveyId;

/**
 * A survey's QR code carries the address already shared, never a new way in: who may answer is
 * still decided by the route it opens. Only while the survey takes responses, so a code printed
 * for it stops leading anywhere once it closes, and a renewed public link leaves old ones behind.
 */
final readonly class SurveyQrCodes
{
    /** PNG sizes offered for download, in pixels */
    public const array PNG_SIZES = [512, 1024, 2048];

    /** The grid an SVG is drawn on: it scales without loss, so the size only sets its proportions */
    public const int SVG_SIZE = 1024;

    public function __construct(
        private SurveyRepositoryInterface $surveys,
        private SurveyLifecycleService $lifecycle,
        private SurveyManagerGate $gate,
        private QrCodeRendererInterface $renderer,
    ) {}

    /**
     * For whoever sees the survey in the panel: its public link while it has one (anyone may
     * answer there, in the mode chosen), the signed-in address otherwise. Null while the survey
     * takes no responses.
     */
    public function shareUrl(SurveyId $id, ?DateTimeImmutable $now = null): ?string
    {
        $now ??= now()->toDateTimeImmutable();
        $survey = $this->surveys->find($id);
        if (! $survey instanceof Survey || ! $survey->isAcceptingResponses($now)) {
            return null;
        }

        $link = $this->lifecycle->publicLink($id, $now);

        return $link instanceof PublicLinkDTO
            ? route('surveys.public', [$id->value, $link->token])
            : route('surveys.respond', $id->value);
    }

    /**
     * For whoever manages the survey's subject on the public site: the address they already copy,
     * where only the people it went to can answer. Never the public link, which is the panel's to
     * hand out. Null while the survey takes no responses.
     *
     * @throws ModelNotFoundException when the survey does not exist
     * @throws AuthorizationException when the person does not manage its subject now
     */
    public function organizerUrl(SurveyId $id, string $userId, ?DateTimeImmutable $now = null): ?string
    {
        $survey = $this->surveys->findOrFail($id);
        if (! $this->gate->canManage($userId, $survey)) {
            throw new AuthorizationException;
        }

        return $survey->isAcceptingResponses($now ?? now()->toDateTimeImmutable())
            ? route('surveys.respond', $id->value)
            : null;
    }

    /**
     * `qr-<title>[-<size>].<extension>`, the title cut to 60 characters of its slug; a title with
     * nothing to slug is named after the survey.
     */
    public function fileName(string $title, RenderedQrCodeDTO $image, int $size = self::SVG_SIZE): string
    {
        $name = rtrim(Str::substr(Str::slug($title), 0, 60), '-');
        if ($name === '') {
            $name = Str::slug((string) __('surveys::filament.survey.label'));
        }

        return 'qr-'.$name.($image->format === QrCodeFormat::Png ? '-'.$size : '').'.'.$image->extension();
    }

    /**
     * Black on white with Quartile correction: posters get scuffed and phones read dark modules on
     * a light background best.
     *
     * @param  int  $size  for PNG, one of PNG_SIZES; an SVG is always drawn on SVG_SIZE
     *
     * @throws InvalidArgumentException when the PNG size is not one offered
     */
    public function render(string $url, QrCodeFormat $format, int $size = self::SVG_SIZE): RenderedQrCodeDTO
    {
        if ($format === QrCodeFormat::Svg) {
            $size = self::SVG_SIZE;
        } elseif (! in_array($size, self::PNG_SIZES, true)) {
            throw new InvalidArgumentException(sprintf('A survey QR code is drawn at %s pixels', implode(', ', self::PNG_SIZES)));
        }

        return $this->renderer->render($url, new QrCodeOptionsDTO(
            size: $size,
            // The quiet zone scanners need: four modules of a code this long are about 6 %
            margin: intdiv($size * 6, 100),
            errorCorrection: QrCodeErrorCorrection::Quartile,
        ), $format);
    }
}
