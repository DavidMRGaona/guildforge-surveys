<?php

declare(strict_types=1);

namespace Modules\Surveys\Listeners;

use App\Domain\Surveys\Events\SurveySubjectEnded;
use Illuminate\Support\Facades\Log;
use Modules\Surveys\Domain\Repositories\PendingSubjectEndRepositoryInterface;
use Throwable;

/**
 * Not queued, and registered before OfferSurveyWhenSubjectEnds: the subject's end is marked
 * pending in the request that announced it, before its notice waits in the queue, so what its
 * organizers do meanwhile still counts as before the end (surveys#160). It runs in the module
 * that ended the subject, so it never fails it: without the mark, things go as they did before.
 */
final readonly class RememberPendingSubjectEnd
{
    public function __construct(private PendingSubjectEndRepositoryInterface $pending) {}

    public function handle(SurveySubjectEnded $event): void
    {
        try {
            $this->pending->remember($event->sourceType, $event->subjectId, now()->toDateTimeImmutable());
        } catch (Throwable $exception) {
            Log::warning('surveys: could not mark a subject\'s end as pending', [
                'source_type' => $event->sourceType,
                'subject_id' => $event->subjectId,
                'exception' => $exception::class,
            ]);
        }
    }
}
