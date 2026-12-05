<?php

declare(strict_types=1);

namespace Modules\Surveys\Filament\Support;

use App\Application\Linking\DTOs\LinkableRecordDTO;
use App\Application\Linking\Services\LinkableRecordLookupInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\Surveys\DTOs\SurveySubjectDTO;
use App\Application\Surveys\Enums\SurveySubjectStatus;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use DateTimeImmutable;

/**
 * The subjects «Duplicar» may copy a subject survey to: those of its type the person finds among
 * the linkable records (a subject type and a linkable type share their name), that the surveys
 * source still offers and that were not cancelled. Whoever duplicates in the panel manages every
 * survey, so any such subject is theirs to pick. A type without linkable records (campaign
 * sessions, say) offers nothing, and the copy stays with its own subject.
 *
 * Offering is not the check: saving asks offers() again.
 */
final readonly class SubjectCopyTargets
{
    public function __construct(
        private LinkableRecordLookupInterface $linkable,
        private SurveySubjectSourceRegistryInterface $sources,
        private TimezoneServiceInterface $timezone,
    ) {}

    public function isAvailable(string $sourceType): bool
    {
        return array_key_exists($sourceType, $this->linkable->types());
    }

    /**
     * Subjects matching the query, named with their date, keyed by id.
     *
     * @return array<string, string>
     */
    public function search(string $sourceType, string $query, string $userId): array
    {
        $found = [];
        foreach ($this->linkable->search($sourceType, $query, $userId) as $record) {
            $subject = $this->subject($sourceType, $record->id);
            if ($subject instanceof SurveySubjectDTO) {
                $found[$record->id] = $this->name($subject);
            }
        }

        return $found;
    }

    public function offers(string $sourceType, string $subjectId, string $userId): bool
    {
        return $this->linkable->find($sourceType, $subjectId, $userId) instanceof LinkableRecordDTO
            && $this->subject($sourceType, $subjectId) instanceof SurveySubjectDTO;
    }

    /**
     * The name of a subject the surveys source offers (the survey's own subject included).
     */
    public function label(string $sourceType, string $subjectId): ?string
    {
        $subject = $this->sources->source($sourceType)?->find($subjectId);

        return $subject instanceof SurveySubjectDTO ? $this->name($subject) : null;
    }

    private function subject(string $sourceType, string $subjectId): ?SurveySubjectDTO
    {
        $subject = $this->sources->source($sourceType)?->find($subjectId);

        return $subject instanceof SurveySubjectDTO && $subject->status !== SurveySubjectStatus::Cancelled ? $subject : null;
    }

    /**
     * Monthly subjects often share a title: the date tells them apart.
     */
    private function name(SurveySubjectDTO $subject): string
    {
        return $subject->startsAt instanceof DateTimeImmutable
            ? (string) __('surveys::filament.actions.duplicate_subject_option', [
                'title' => $subject->title,
                'date' => $this->timezone->format($subject->startsAt, 'd/m/Y'),
            ])
            : $subject->title;
    }
}
