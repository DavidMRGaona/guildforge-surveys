<?php

declare(strict_types=1);

namespace Modules\Surveys\Filament\Resources\SurveyResource\Pages;

use App\Filament\Concerns\HasKnowledgeGuideAction;
use Filament\Resources\Pages\ViewRecord;
use Modules\Surveys\Filament\Actions\SurveyHeaderActions;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Support\SurveyFormData;

/**
 * The survey's form, read-only: where a moderator without surveys.manage reads what they review.
 */
final class ViewSurvey extends ViewRecord
{
    use HasKnowledgeGuideAction;

    protected static string $resource = SurveyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...SurveyHeaderActions::forReadOnlyPage(fn () => $this->refreshFormData(SurveyFormData::SET_BY_STATUS)),
            ...SurveyHeaderActions::help($this->knowledgeGuideAction('surveys.panel.open-share-close')),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return SurveyFormData::forFill($data);
    }
}
