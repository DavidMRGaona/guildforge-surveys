<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A subject whose end was announced and whose end notice has not been handled yet.
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at when its end was last announced
 */
final class PendingSubjectEndModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'surveys_pending_subject_ends';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = ['id', 'subject_type', 'subject_id'];
}
