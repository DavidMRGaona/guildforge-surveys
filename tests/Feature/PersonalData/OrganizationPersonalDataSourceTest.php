<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SubjectEndChoiceModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyOrganizerModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyTemplateModel;
use Modules\Surveys\Infrastructure\PersonalData\OrganizationPersonalDataSource;
use Modules\Surveys\Tests\Support\BuildsActivityResponses;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class OrganizationPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use BuildsActivityResponses;

    protected ?string $moduleName = 'surveys';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(OrganizationPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $this->rejected((string) $subject->userId(), (string) UserModel::factory()->create()->id, "{$person->name()} tiene que revisarla");
        $this->rejected((string) UserModel::factory()->create()->id, (string) $subject->userId(), "Lo dice {$person->firstName}");
    }

    protected function personalDataTables(): array
    {
        return ['surveys_surveys', 'surveys_organizers', 'surveys_templates', 'surveys_subject_end_choices'];
    }

    public function test_the_copy_says_what_the_person_did_and_never_who_else_did(): void
    {
        $user = UserModel::factory()->create(['name' => 'Eva']);
        $moderator = UserModel::factory()->create(['name' => 'Moderadora Secreta']);
        $survey = $this->rejected($user->id, $moderator->id, 'Falta la fecha');
        SurveyOrganizerModel::query()->create(['survey_id' => $survey->id, 'user_id' => $user->id]);
        SurveyOrganizerModel::query()->create(['survey_id' => $survey->id, 'user_id' => $moderator->id]);
        $template = SurveyTemplateModel::query()->create(['name' => 'Fin de partida', 'kind' => 'form', 'definition' => ['sections' => []], 'created_by' => $user->id]);
        SubjectEndChoiceModel::query()->create(['subject_type' => 'example-thing', 'subject_id' => 'thing-1', 'mode' => 'template', 'template_id' => $template->id, 'chosen_by' => $user->id]);

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount($user->id));

        $this->assertSame(['organized', 'created', 'submitted'], $export->data['surveys'][0]['roles']);
        $this->assertSame('Falta la fecha', $export->data['surveys'][0]['rejection_reason']);
        $this->assertSame('Fin de partida', $export->data['templates'][0]['name']);
        $this->assertSame('Fin de partida', $export->data['end_choices'][0]['template']);
        $this->assertSame('Falta la fecha', $export->records[0]->fields['Motivo del rechazo']);
        $everything = (string) json_encode([$export->data, $export->records]);
        $this->assertStringNotContainsString($moderator->id, $everything);
        $this->assertStringNotContainsString('Secreta', $everything);
    }

    public function test_a_rejected_survey_stays_rejected_and_keeps_its_date_of_change(): void
    {
        $user = UserModel::factory()->create();
        $survey = $this->rejected($user->id, (string) UserModel::factory()->create()->id, 'Falta la fecha');
        SurveyModel::query()->toBase()->where('id', $survey->id)->update(['updated_at' => '2030-01-01 10:00:00']);

        DB::transaction(fn () => $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount($user->id)));

        $this->assertSame('Motivo retirado', $this->app->make(SurveyRepositoryInterface::class)->findOrFail(SurveyId::fromString($survey->id))->rejectionReason());
        $this->assertSame($user->id, $survey->refresh()->submitted_by);
        $this->assertSame('2030-01-01 10:00:00', SurveyModel::query()->toBase()->where('id', $survey->id)->value('updated_at'));
    }

    private function rejected(string $submittedBy, string $reviewedBy, string $reason): SurveyModel
    {
        return $this->activitySurvey([
            'status' => 'draft',
            'created_by' => $submittedBy,
            'submitted_by' => $submittedBy,
            'submitted_for_review_at' => now()->subDay(),
            'reviewed_by' => $reviewedBy,
            'reviewed_at' => now(),
            'rejection_reason' => $reason,
        ]);
    }
}
