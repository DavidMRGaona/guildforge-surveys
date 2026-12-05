<?php

declare(strict_types=1);

namespace Modules\Surveys\Domain\Repositories;

use DateTimeImmutable;

/**
 * Subjects whose module announced their end while the queued end notice has not reached the
 * surveys module yet. Until it does, the subject counts as not ended for its end survey. A mark
 * older than EXPIRES_AFTER_HOURS no longer counts: its notice failed for good, and the subject
 * is treated as ended, as its module says.
 */
interface PendingSubjectEndRepositoryInterface
{
    public const int EXPIRES_AFTER_HOURS = 24;

    /**
     * Its end was announced now; a repeated end starts the wait again.
     */
    public function remember(string $sourceType, string $subjectId, DateTimeImmutable $now): void;

    /**
     * Its end notice was handled.
     */
    public function forget(string $sourceType, string $subjectId): void;

    /**
     * Within a transaction: holds the mark, when there is one, until it commits, so forgetting
     * it (the end notice handled) waits for whatever is being prepared on it.
     */
    public function isPending(string $sourceType, string $subjectId, DateTimeImmutable $now): bool;
}
