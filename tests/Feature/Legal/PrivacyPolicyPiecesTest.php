<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Application\Surveys\DTOs\SurveyGuestDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\Storage;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\PersonalData\GuestAnonymizer;
use Modules\Surveys\Infrastructure\PersonalData\OrganizationPersonalDataSource;
use Modules\Surveys\Infrastructure\PersonalData\ParticipationPersonalDataSource;
use Modules\Surveys\Tests\Support\BuildsPersonalData;
use Modules\Surveys\Tests\Support\ExampleFiles;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Tests\Support\Legal\PrivacyPolicyPiecesTestCase;

/**
 * What the privacy policy says of the surveys (surveys#205), against what the module does.
 */
final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
{
    use BuildsPersonalData;

    protected ?string $moduleName = 'surveys';

    public function test_the_policy_is_written_with_the_text_of_the_module(): void
    {
        $policy = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertContains('surveys', $policy->ownTextModules);
        $this->assertNotContains('surveys', $policy->reserveModules);
        $this->assertNotContains('surveys', array_map(static fn ($gap): string => $gap->module, $policy->gaps));

        foreach (['<h3>Encuestas</h3>', '<h3>Gestión de encuestas</h3>', 'Quienes organizan la actividad, que en las encuestas con nombre pueden ver qué respondió, con su nombre público', 'una huella de su correo, que por sí sola no permite recuperarlo'] as $said) {
            $this->assertStringContainsString($said, $policy->html);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
    }

    /**
     * «en las encuestas con nombre se borran los textos que escribió y los archivos que subió, y lo que eligió
     * sigue contando», while the anonymous ones stay with their files
     */
    public function test_an_erasure_takes_texts_and_files_of_named_surveys_only(): void
    {
        $said = $this->policyPieces()->uses[0]->retention;
        $this->assertStringContainsString('en las encuestas con nombre se borran los textos que escribió y los archivos que subió, y lo que eligió sigue contando en los resultados sin su nombre.', $said);
        $this->assertStringContainsString('El sitio no sabe de quién es cada una, así que no se incluyen en la copia de sus datos ni se pueden borrar a petición suya.', $said);

        $user = UserModel::factory()->create();
        foreach ([false, true] as $anonymous) {
            [$id] = $this->openTo([$user], [], anonymous: $anonymous);
            $this->respond($id, Respondent::account((string) $user->id), ['q-day' => ['option' => 'o-1'], 'q-text' => 'Muy bien'], ExampleFiles::incoming('q-file', ExampleFiles::photo('foto.jpg')));
        }
        $this->assertCount(2, Storage::disk('local')->allFiles());

        $this->app->make(ParticipationPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount((string) $user->id));

        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(2, SurveyAnswerModel::query()->where('option_id', 'o-1')->count());
        $texts = SurveyAnswerModel::query()->where('question_id', 'q-text')->pluck('text_value')->all();
        sort($texts);
        $this->assertSame(['', 'Muy bien'], $texts);
    }

    /**
     * «El correo se borra al cerrar la encuesta. Desde entonces … puede quedar una huella», until the data go
     */
    public function test_closing_changes_the_address_for_a_trace_that_goes_with_the_data(): void
    {
        [$id] = $this->openTo([], [new SurveyGuestDTO('guest-1', 'Ana', 'ana@example.org')]);
        $this->closeSurvey($id);

        $guest = SurveyRecipientModel::query()->where('survey_id', $id->value)->sole();
        $this->assertNull($guest->guest_email);
        $this->assertNotNull($guest->email_fingerprint);

        $this->app->make(ParticipationPersonalDataSource::class)->eraseFor(PersonalDataSubject::forEmail('ana@example.org'));

        $this->assertNull($guest->refresh()->email_fingerprint);
        $years = [1 => 'un año', 2 => 'dos años'][GuestAnonymizer::YEARS_WITHOUT_NEWS_UNTIL_OVER];
        $this->assertStringContainsString("{$years} después de su última respuesta", $this->policyPieces()->uses[0]->retention);
    }

    /**
     * «se borra el motivo del rechazo», and the survey stays
     */
    public function test_the_reason_of_a_rejection_goes_with_whoever_sent_the_survey(): void
    {
        $this->assertStringContainsString('se borra el motivo del rechazo', $this->policyPieces()->uses[1]->retention);
        $user = (string) UserModel::factory()->create()->id;
        [$id] = $this->openTo([], []);
        SurveyModel::query()->whereKey($id->value)->update(['submitted_by' => $user, 'rejection_reason' => 'Falta la fecha']);

        $this->app->make(OrganizationPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount($user));

        $survey = SurveyModel::query()->whereKey($id->value)->sole();
        $this->assertSame(['Motivo retirado', $user], [$survey->rejection_reason, $survey->submitted_by]);
    }
}
