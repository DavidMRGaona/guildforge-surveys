<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SubjectEndChoiceModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyOrganizerModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyTemplateModel;

/**
 * What an account did to run surveys: the ones it organizes, wrote, sent to review or reviewed, its
 * templates and the survey it chose for the end of an activity. Never who else took part in them.
 *
 * Erasing keeps who did what as an id, which names nobody once the core has anonymized the account.
 * The reason a survey was rejected for goes, whether the person wrote it or it was written to them;
 * other words stand in its place, since a rejected survey without a reason would no longer be one.
 */
final readonly class OrganizationPersonalDataSource implements PersonalDataSourceInterface
{
    /** What the person did => who did it and when, on the survey. */
    private const array ROLES = [
        'created' => ['created_by', 'created_at'],
        'changed' => ['last_changed_by', null],
        'submitted' => ['submitted_by', 'submitted_for_review_at'],
        'reviewed' => ['reviewed_by', 'reviewed_at'],
    ];

    public function __construct(
        private TimezoneServiceInterface $timezone,
        private SurveySubjectSourceRegistryInterface $subjects,
        private SurveyLocks $locks,
    ) {}

    public function key(): string
    {
        return 'surveys.organization';
    }

    public function label(): string
    {
        return __('surveys::personal_data.organization.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('surveys::personal_data.organization.categories.organization'),
            __('surveys::personal_data.organization.categories.organization_purpose'),
            PersonalDataLegalBasis::LegitimateInterests,
        )];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();
        if ($userId === null) {
            return PersonalDataExportDTO::nothing();
        }

        $data = ['surveys' => [], 'templates' => [], 'end_choices' => []];
        $records = [];

        $organized = SurveyOrganizerModel::query()->where('user_id', $userId)->select('survey_id');
        $surveys = SurveyModel::query()
            ->where(static function (Builder $query) use ($userId, $organized): void {
                $query->whereIn('id', $organized);
                foreach (self::ROLES as [$column]) {
                    $query->orWhere($column, $userId);
                }
            })
            ->orderBy('created_at')->orderBy('id')->get();
        $organizedIds = array_flip($organized->clone()->pluck('survey_id')->all());

        foreach ($surveys as $survey) {
            [$data['surveys'][], $records[]] = $this->survey($survey, $userId, isset($organizedIds[$survey->id]));
        }

        foreach (SurveyTemplateModel::query()->where('created_by', $userId)->orderBy('created_at')->orderBy('id')->get() as $template) {
            $data['templates'][] = ['id' => $template->id, 'name' => $template->name, 'created_at' => $this->timezone->iso($template->created_at)];
            $records[] = new PersonalDataRecordDTO(
                __('surveys::personal_data.organization.records.template', ['name' => $template->name]),
                [$this->field('created') => $this->when($template->created_at)],
            );
        }

        foreach (SubjectEndChoiceModel::query()->where('chosen_by', $userId)->orderBy('created_at')->orderBy('id')->get() as $choice) {
            $template = $choice->template_id === null ? null : SurveyTemplateModel::query()->find($choice->template_id)?->name;
            $activity = $this->subjects->source($choice->subject_type)?->find($choice->subject_id)?->title;
            $data['end_choices'][] = [
                'activity_type' => $choice->subject_type,
                'activity_id' => $choice->subject_id,
                'activity' => $activity,
                'template' => $template,
                'chosen_at' => $this->timezone->iso($choice->updated_at),
            ];
            $records[] = new PersonalDataRecordDTO(
                $activity === null
                    ? __('surveys::personal_data.organization.records.end_choice_gone')
                    : __('surveys::personal_data.organization.records.end_choice', ['activity' => $activity]),
                [
                    $this->field('template') => $template ?? $this->field($choice->mode === SubjectEndChoiceModel::MODE_NONE ? 'no_survey' : 'template_gone'),
                    $this->field('chosen_at') => $this->when($choice->updated_at),
                ],
            );
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $userId = $subject->userId();
        if ($userId === null) {
            return PersonalDataErasureDTO::erased();
        }

        DB::transaction(function () use ($subject, $userId): void {
            $this->locks->person($userId, $subject->email());

            // Without model events nor a new date of change: nothing about the survey itself changed
            SurveyLocks::rejectedWith($userId)->toBase()->update(['rejection_reason' => __('surveys::personal_data.removed_reason')]);
        });

        return PersonalDataErasureDTO::anonymized();
    }

    /**
     * @return array{array<string, mixed>, PersonalDataRecordDTO}
     */
    private function survey(SurveyModel $survey, string $userId, bool $organizes): array
    {
        $roles = $organizes ? ['organized'] : [];
        $data = ['id' => $survey->id, 'title' => $survey->title];
        $fields = $organizes ? [$this->field('organized') => __('surveys::personal_data.yes')] : [];

        foreach (self::ROLES as $role => [$who, $when]) {
            if ($survey->getAttribute($who) !== $userId) {
                continue;
            }

            $roles[] = $role;
            $at = $when === null ? null : $survey->getAttribute($when);
            $at = $at instanceof DateTimeInterface ? $at : null;
            $data["{$role}_at"] = $this->timezone->iso($at);
            $fields[$this->field($role)] = $when === null ? __('surveys::personal_data.yes') : $this->when($at);
        }
        $data['roles'] = $roles;

        // Written to whoever sent the survey, by whoever reviewed it: a datum of both
        if ($survey->rejection_reason !== null && array_intersect($roles, ['submitted', 'reviewed']) !== []) {
            $data['rejection_reason'] = $survey->rejection_reason;
            $fields[$this->field('rejection_reason')] = $survey->rejection_reason;
        }

        return [$data, new PersonalDataRecordDTO(__('surveys::personal_data.organization.records.survey', ['title' => $survey->title]), $fields)];
    }

    private function field(string $name): string
    {
        return __("surveys::personal_data.organization.fields.{$name}");
    }

    private function when(?DateTimeInterface $instant): string
    {
        return $instant instanceof DateTimeInterface ? $this->timezone->format($instant) : __('surveys::personal_data.none');
    }
}
