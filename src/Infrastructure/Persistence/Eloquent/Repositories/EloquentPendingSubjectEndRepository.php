<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Surveys\Domain\Repositories\PendingSubjectEndRepositoryInterface;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\PendingSubjectEndModel;

final readonly class EloquentPendingSubjectEndRepository implements PendingSubjectEndRepositoryInterface
{
    public function __construct(private TimezoneServiceInterface $timezone) {}

    public function remember(string $sourceType, string $subjectId, DateTimeImmutable $now): void
    {
        // A savepoint: an end announced twice at once fails the unique key without aborting a
        // caller's transaction on PostgreSQL
        DB::transaction(function () use ($sourceType, $subjectId, $now): void {
            $model = PendingSubjectEndModel::query()->firstOrNew(['subject_type' => $sourceType, 'subject_id' => $subjectId]);
            $model->updated_at = Carbon::instance($now);
            $model->save();

            // Marks whose notice failed for good no longer count: nothing else would delete them
            PendingSubjectEndModel::query()->where('updated_at', '<=', $this->expiredAt($now))->delete();
        });
    }

    public function forget(string $sourceType, string $subjectId): void
    {
        PendingSubjectEndModel::query()
            ->where('subject_type', $sourceType)
            ->where('subject_id', $subjectId)
            ->delete();
    }

    public function isPending(string $sourceType, string $subjectId, DateTimeImmutable $now): bool
    {
        return PendingSubjectEndModel::query()
            ->where('subject_type', $sourceType)
            ->where('subject_id', $subjectId)
            ->where('updated_at', '>', $this->expiredAt($now))
            ->lockForUpdate()
            ->first(['id']) instanceof PendingSubjectEndModel;
    }

    private function expiredAt(DateTimeImmutable $now): DateTimeImmutable
    {
        // Bindings bypass the model's storage zone
        return $this->timezone->toStorage($now->modify('-'.self::EXPIRES_AFTER_HOURS.' hours'));
    }
}
