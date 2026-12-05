<?php

declare(strict_types=1);

namespace Modules\Surveys\Http\Support;

use Illuminate\Http\Request;
use Modules\Surveys\Application\DTOs\IncomingFile;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The files sent as answers[<question id>], for a response or its preview.
 */
final class IncomingAnswerFiles
{
    /**
     * One larger than PHP takes arrives without contents: it is passed on as too large, so
     * the question says so.
     *
     * @return list<IncomingFile>
     */
    public static function from(Request $request): array
    {
        // Nested lists (answers[q][]) can be forged too: only a file per question counts
        $sent = $request->files->all()['answers'] ?? null;
        if (! is_array($sent)) {
            return [];
        }

        $files = [];
        foreach ($sent as $questionId => $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $tooLarge = in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            if (! $file->isValid() && ! $tooLarge) {
                continue;
            }

            $files[] = new IncomingFile(
                questionId: (string) $questionId,
                path: $tooLarge ? '' : (string) $file->getRealPath(),
                clientName: $file->getClientOriginalName(),
                size: $tooLarge ? PHP_INT_MAX : (int) $file->getSize(),
            );
        }

        return $files;
    }
}
