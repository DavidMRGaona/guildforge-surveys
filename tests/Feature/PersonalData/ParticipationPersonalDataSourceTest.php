<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\Services\UserServiceInterface;
use App\Application\Surveys\DTOs\SurveyGuestDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\Surveys\Application\Contracts\AnswerFileStoreInterface;
use Modules\Surveys\Application\Contracts\SurveyNotifierInterface;
use Modules\Surveys\Application\Contracts\SurveyResultsQueryInterface;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Enums\VoterNames;
use Modules\Surveys\Application\Services\PublicLinkAccessService;
use Modules\Surveys\Application\Services\ResultsService;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Domain\Exceptions\NotInvitedException;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Export\SurveyExportTable;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerFileModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyParticipationModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;
use Modules\Surveys\Infrastructure\PersonalData\AnswersInWords;
use Modules\Surveys\Infrastructure\PersonalData\OrganizationPersonalDataSource;
use Modules\Surveys\Infrastructure\PersonalData\ParticipationPersonalDataSource;
use Modules\Surveys\Tests\Support\BuildsPersonalData;
use Modules\Surveys\Tests\Support\ExampleFiles;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class ParticipationPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use BuildsPersonalData;

    protected ?string $moduleName = 'surveys';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
    }

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ParticipationPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $answers = ['q-day' => ['option' => '__other__', 'other' => "Pregunta por {$person->firstName}"], 'q-text' => "Soy {$person->name()}, {$person->phone},{$person->email}."];
        $photo = fn () => ExampleFiles::incoming('q-file', ExampleFiles::photo("{$person->lastName}.jpg"));

        if ($subject->isAccount()) {
            [$id] = $this->openTo([UserModel::query()->findOrFail($subject->userId())], []);
            $this->respond($id, Respondent::account((string) $subject->userId()), $answers, $photo());
        }

        // Also for an account: as a guest, before it existed. One survey still open, another closed
        foreach ([false, true] as $closed) {
            [$id, $opened] = $this->openTo([], [new SurveyGuestDTO('guest-1', $person->name(), trim($person->email))]);
            SurveyRecipientModel::query()->where('survey_id', $id->value)->sole()->update(['guest_email' => $person->email]);
            $this->respond($id, Respondent::guest($opened->guestTokens['guest-1']), $answers, $photo());
            if ($closed) {
                $this->closeSurvey($id);
            }
        }
    }

    protected function personalDataTables(): array
    {
        return ['surveys_recipients', 'surveys_participations', 'surveys_responses', 'surveys_answers', 'surveys_answer_files'];
    }

    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return true;
    }

    public function test_erasing_a_guest_empties_everything_that_leads_to_them_and_changes_no_count(): void
    {
        [$id, $token] = $this->openToAna();
        $this->respond($id, Respondent::guest($token), $this->answers(), ExampleFiles::incoming('q-file', ExampleFiles::photo('ana.jpg')));
        $before = $this->counts($id);
        $this->assertCount(1, Storage::disk('local')->allFiles());

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $this->erase(PersonalDataSubject::forEmail(' ANA@example.test')));

        $recipient = $this->recipient($id);
        foreach (['guest_reference', 'guest_name', 'guest_email', 'token', 'token_hash', 'email_fingerprint'] as $column) {
            $this->assertNull($recipient->getRawOriginal($column), $column);
        }
        $this->assertNull(SurveyParticipationModel::query()->sole()->token_hash);
        $response = SurveyResponseModel::query()->sole();
        $this->assertSame('Invitado/a', $response->guest_name);
        $this->assertNull($response->recipient_id);
        $this->assertTrue($response->person_removed);

        $this->assertSame(0, SurveyAnswerFileModel::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame($before, $this->counts($id));
        $answers = SurveyAnswerModel::query()->pluck('text_value', 'question_id')->all();
        $this->assertSame(['q-date' => '2030-01-01', 'q-day' => '', 'q-file' => '', 'q-text' => ''], collect($answers)->sortKeys()->all());
    }

    public function test_the_results_say_how_many_texts_and_files_went(): void
    {
        [$id, $token] = $this->openToAna();
        $this->respond($id, Respondent::guest($token), $this->answers(), ExampleFiles::incoming('q-file', ExampleFiles::photo()));
        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));

        $questions = [];
        foreach ($this->app->make(ResultsService::class)->forPanel($id)->questions as $question) {
            $questions[$question->questionId] = $question;
        }
        $this->assertSame([], $questions['q-text']->texts);
        $this->assertSame(1, $questions['q-text']->removed);
        $this->assertSame(1, $questions['q-day']->removed);
        $this->assertSame(1, $questions['q-file']->removed);
        $this->assertSame(0, $questions['q-date']->removed);
        $this->assertSame(1, $questions['q-text']->answered);

        $row = iterator_to_array($this->app->make(SurveyExportTable::class)->build($id)->rows)[0];
        $this->assertSame(['Invitado/a', 'Otra: texto borrado', 'Texto borrado', '2030-01-01', 'Archivo borrado'], array_slice($row, 1));
    }

    public function test_the_link_of_an_erased_guest_stops_working(): void
    {
        [$id, $token] = $this->openToAna();
        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));

        $this->assertSame(SubmissionService::STATE_NOT_INVITED, $this->app->make(SubmissionService::class)->stateFor($id, Respondent::guest($token)));
        $this->assertSame(0, $this->app->make(SurveyNotifierInterface::class)->remindPending($id));
        $this->expectException(NotInvitedException::class);
        $this->respond($id, Respondent::guest($token), ['q-text' => 'Otra vez']);
    }

    public function test_nobody_answers_twice_through_the_verified_link_after_being_erased(): void
    {
        Notification::fake();
        $account = UserModel::factory()->create(['email' => 'eva@example.test', 'email_verified_at' => now()]);
        [$id, $opened] = $this->openTo([$account], [$this->ana()], verifiedLink: true);
        $access = $this->app->make(PublicLinkAccessService::class);
        $this->respond($id, Respondent::guest($opened->guestTokens['guest-1']), $this->answers());
        $this->respond($id, Respondent::account($account->id), $this->answers());
        $access->requestLink($id, (string) $opened->publicToken, 'luis@example.test');
        $luis = SurveyRecipientModel::query()->where('source', SurveyRecipientModel::SOURCE_PUBLIC_LINK)->sole();
        $this->respond($id, Respondent::guest((string) $luis->token), $this->answers());

        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));
        $this->erase(PersonalDataSubject::forEmail('luis@example.test'));
        $this->app->make(UserServiceInterface::class)->anonymize($account->id);
        Notification::fake();

        foreach (['ana@example.test', 'Luis+otra@example.test', 'eva@example.test'] as $address) {
            $access->requestLink($id, (string) $opened->publicToken, $address);
        }
        Notification::assertNothingSent();
        $this->assertSame(3, SurveyRecipientModel::query()->count());

        // The mark goes when the survey closes: nobody can answer any more
        $this->closeSurvey($id);
        $this->assertSame(0, SurveyRecipientModel::query()->whereNotNull('guest_reference')->count());
    }

    public function test_an_erased_guest_who_never_answered_leaves_no_mark(): void
    {
        [$id] = $this->openToAna(verifiedLink: true);

        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));

        $this->assertNull($this->recipient($id)->guest_reference);
    }

    public function test_a_closed_survey_still_finds_its_guest_by_a_fingerprint_of_the_address(): void
    {
        [$id, $token] = $this->openToAna();
        $this->respond($id, Respondent::guest($token), $this->answers());
        $this->closeSurvey($id);

        $recipient = $this->recipient($id);
        $this->assertNull($recipient->guest_email);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $recipient->email_fingerprint);
        $this->assertNotSame(hash('sha256', 'ana@example.test'), $recipient->email_fingerprint);

        $export = $this->export('ana@example.test');
        $this->assertSame('Ana García', $export->data['surveys'][0]['guest']['name']);
        $this->assertSame('Me ha gustado', $export->records[0]->fields['¿Qué te ha parecido?']);
        $this->assertTrue($this->export('ana+otra@example.test')->isEmpty(), 'Another address is somebody else.');

        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));
        $this->assertSame('Invitado/a', SurveyResponseModel::query()->sole()->guest_name);
        $this->assertTrue($this->export('ana@example.test')->isEmpty());
    }

    public function test_an_address_that_cannot_be_read_never_stops_the_closing_and_stops_any_erasure(): void
    {
        [$id] = $this->openToAna();
        SurveyRecipientModel::query()->toBase()->update(['guest_email' => 'encrypted with another key']);

        try {
            $this->erase(PersonalDataSubject::forEmail('luis@example.test'));
            $this->fail('It could be the address asked for.');
        } catch (DecryptException) {
            $this->assertSame('Ana García', $this->recipient($id)->guest_name);
        }

        $this->closeSurvey($id);

        $this->assertNull($this->recipient($id)->getRawOriginal('guest_email'));
        $this->assertNull($this->recipient($id)->email_fingerprint);
    }

    public function test_two_addresses_of_the_same_mailbox_are_erased_one_by_one(): void
    {
        [$id, $opened] = $this->openTo([], [$this->ana(), new SurveyGuestDTO('guest-2', 'Ana otra vez', 'ana+mesa@example.test')], verifiedLink: true);
        foreach ($opened->guestTokens as $token) {
            $this->respond($id, Respondent::guest($token), $this->answers());
        }

        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));
        $this->assertSame(1, SurveyRecipientModel::query()->whereNotNull('guest_name')->count());
        $this->erase(PersonalDataSubject::forEmail('ana+mesa@example.test'));

        $this->assertSame(1, SurveyRecipientModel::query()->whereNotNull('guest_reference')->count());
        $this->assertSame(2, SurveyResponseModel::query()->where('guest_name', 'Invitado/a')->count());
    }

    public function test_an_anonymous_survey_answered_through_the_public_link_keeps_nothing_after_it_closes(): void
    {
        [$id, $opened] = $this->openTo([], [], anonymous: true, verifiedLink: true);
        $this->app->make(PublicLinkAccessService::class)->requestLink($id, (string) $opened->publicToken, 'ana@example.test');

        $this->closeSurvey($id);

        $this->assertNull($this->recipient($id)->email_fingerprint);
        $this->assertTrue($this->export('ana@example.test')->isEmpty());
    }

    public function test_a_named_response_through_the_public_link_belongs_to_the_address(): void
    {
        [$id, $opened] = $this->openTo([], [], verifiedLink: true);
        $this->app->make(PublicLinkAccessService::class)->requestLink($id, (string) $opened->publicToken, 'ana@example.test');
        $this->respond($id, Respondent::guest((string) $this->recipient($id)->token), $this->answers());
        $this->closeSurvey($id);

        $this->assertSame('Me ha gustado', $this->export('ana@example.test')->records[0]->fields['¿Qué te ha parecido?']);
        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));

        $this->assertSame('', SurveyAnswerModel::query()->where('question_id', 'q-text')->sole()->text_value);
    }

    public function test_nothing_of_an_anonymous_survey_is_related_to_whoever_answered_it(): void
    {
        $account = UserModel::factory()->create(['email' => 'eva@example.test', 'email_verified_at' => now()]);
        $other = UserModel::factory()->create();
        [$id, $opened] = $this->openTo([$account, $other], [$this->ana()], anonymous: true);
        $this->respond($id, Respondent::guest($opened->guestTokens['guest-1']), $this->answers(), ExampleFiles::incoming('q-file', ExampleFiles::photo()));
        $this->respond($id, Respondent::account($account->id), ['q-text' => 'Lo de Eva']);
        SurveyRecipientModel::query()->where('user_id', $other->id)->update(['reminded_at' => now()]);
        $tables = ['surveys_responses', 'surveys_answers', 'surveys_answer_files'];
        $before = array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
        $this->assertSame([null, null], SurveyResponseModel::query()->pluck('recipient_id')->all());

        $answered = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount($account->id));
        $silent = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount($other->id));
        $guest = $this->export('ana@example.test');

        // Whether they answered cannot be told from the copy, not even by a reminder
        $this->assertSame($silent->data, $answered->data);
        $this->assertEquals($silent->records, $answered->records);
        $this->assertArrayNotHasKey('reminded_at', $answered->data['surveys'][0]);
        $this->assertNull($answered->data['surveys'][0]['answered']);
        $this->assertStringContainsString('El sitio apunta si has respondido', $answered->records[0]->fields['Respondida']);
        $this->assertStringNotContainsString('Lo de Eva', (string) json_encode($answered));
        $this->assertStringNotContainsString('Me ha gustado', (string) json_encode($guest));

        $this->erase(PersonalDataSubject::forAccount($account->id));
        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));

        $this->assertSame($before, array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), $tables));
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertNull(SurveyRecipientModel::query()->whereNull('user_id')->sole()->guest_name);
    }

    public function test_the_copy_holds_the_answers_and_never_anybody_else(): void
    {
        $account = UserModel::factory()->create(['email' => 'eva@example.test', 'email_verified_at' => now()]);
        [$id, $opened] = $this->openTo([$account], [$this->ana()]);
        $this->respond($id, Respondent::guest($opened->guestTokens['guest-1']), ['q-day' => 'o-2', 'q-text' => 'Lo de Ana', 'q-date' => '2030-01-02'], ExampleFiles::incoming('q-file', ExampleFiles::photo('foto de ana.jpg')));
        $this->respond($id, Respondent::account($account->id), ['q-text' => 'Lo de Eva']);

        $export = $this->export('ana@example.test');

        $survey = $export->data['surveys'][0];
        $this->assertSame('Valora la partida', $survey['title']);
        $this->assertSame('Partida de ejemplo', $survey['about']);
        $this->assertTrue($survey['answered']);
        $this->assertSame(['name' => 'Ana García', 'email' => 'ana@example.test'], $survey['guest']);
        $this->assertSame(['question' => '¿Qué día?', 'values' => [['option' => 'Sábado']]], $survey['answers'][0]);
        $this->assertSame('foto de ana.jpg', $survey['answers'][3]['values'][0]['file']);

        $fields = $export->records[0]->fields;
        $this->assertSame('Encuesta "Valora la partida"', $export->records[0]->title);
        $this->assertSame('Sábado', $fields['¿Qué día?']);
        $this->assertSame('Lo de Ana', $fields['¿Qué te ha parecido?']);
        $this->assertSame('02/01/2030', $fields['¿Cuándo jugaste?']);
        $this->assertStringContainsString('foto de ana.jpg', $fields['Una foto']);
        $this->assertStringContainsString('Puedes pedir el archivo a la asociación', $fields['Una foto']);

        $everything = (string) json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Eva', $everything);
        $this->assertStringNotContainsString($opened->guestTokens['guest-1'], $everything);
    }

    #[TestWith(['es', '1.º Catan. 2.º Carcassonne', '1,5 MB'])]
    #[TestWith(['en', 'Place 1: Catan. Place 2: Carcassonne', '1.5 MB'])]
    public function test_places_and_sizes_are_written_as_in_the_language_of_the_site(string $locale, string $places, string $size): void
    {
        app()->setLocale($locale);

        $fields = $this->app->make(AnswersInWords::class)->fields([
            ['question' => 'Orden', 'values' => [['place' => 1, 'option' => 'Catan'], ['place' => 2, 'option' => 'Carcassonne']]],
            ['question' => 'Foto', 'values' => [['file' => 'foto.jpg', 'content_type' => 'image/jpeg', 'size' => 1_572_864]]],
        ], []);

        $this->assertSame($places, $fields['Orden']);
        $this->assertStringContainsString($size, $fields['Foto']);
    }

    public function test_an_account_keeps_its_id_and_loses_what_it_wrote(): void
    {
        $account = UserModel::factory()->create();
        [$id] = $this->openTo([$account], []);
        $this->respond($id, Respondent::account($account->id), $this->answers(), ExampleFiles::incoming('q-file', ExampleFiles::photo()));
        $before = $this->counts($id);

        $this->app->make(UserServiceInterface::class)->anonymize($account->id);

        $response = SurveyResponseModel::query()->sole();
        $this->assertSame($account->id, $response->user_id);
        $this->assertNull($response->guest_name);
        $this->assertTrue($response->person_removed);
        $this->assertSame('', SurveyAnswerModel::query()->where('question_id', 'q-text')->sole()->text_value);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame($before, $this->counts($id));
    }

    public function test_an_anonymized_account_cannot_answer_any_more(): void
    {
        $account = UserModel::factory()->create();
        [$id] = $this->openTo([$account], []);
        $this->app->make(UserServiceInterface::class)->anonymize($account->id);

        $this->expectException(NotInvitedException::class);
        $this->respond($id, Respondent::account($account->id), $this->answers());
    }

    public function test_an_account_with_an_unverified_address_leaves_the_guest_of_that_address_alone(): void
    {
        $user = UserModel::factory()->create(['email' => 'ana@example.test', 'email_verified_at' => null]);
        [$id] = $this->openToAna();
        $subject = PersonalDataSubject::forAccount($user->id);

        $this->assertTrue($this->personalDataSource()->exportFor($subject)->isEmpty());
        $this->erase($subject);

        $this->assertSame('ana@example.test', $this->recipient($id)->guest_email);
    }

    public function test_a_response_from_before_the_link_to_its_recipient_is_found_by_a_name_nobody_shares(): void
    {
        [$id, $opened] = $this->openTo([], [$this->ana(), new SurveyGuestDTO('guest-2', 'Luis', 'luis@example.test'), new SurveyGuestDTO('guest-3', 'Luis', 'otro@example.test')]);
        foreach ($opened->guestTokens as $token) {
            $this->respond($id, Respondent::guest($token), $this->answers());
        }
        SurveyResponseModel::query()->update(['recipient_id' => null]);

        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));
        $this->erase(PersonalDataSubject::forEmail('luis@example.test'));

        // Which of the two answers is Luis's cannot be told: they wait for the retention period
        $this->assertSame(['Invitado/a', 'Luis', 'Luis'], SurveyResponseModel::query()->orderBy('guest_name')->pluck('guest_name')->all());
    }

    public function test_no_mark_is_left_where_nobody_will_answer_again(): void
    {
        $account = UserModel::factory()->create(['email' => 'eva@example.test', 'email_verified_at' => now()]);
        [$id, $opened] = $this->openTo([$account], [$this->ana()], verifiedLink: true);
        $this->respond($id, Respondent::guest($opened->guestTokens['guest-1']), $this->answers());
        $this->respond($id, Respondent::account($account->id), $this->answers());

        foreach (['pending_review', 'draft', 'open'] as $status) {
            DB::beginTransaction();
            SurveyModel::query()->findOrFail($id->value)->update(['status' => $status, 'closes_at' => now()->subMinute()]);
            $this->erase(PersonalDataSubject::forEmail('ana@example.test'));
            $this->erase(PersonalDataSubject::forAccount($account->id));
            $this->assertSame(0, SurveyRecipientModel::query()->whereNotNull('guest_reference')->count(), $status);
            DB::rollBack();
        }
    }

    public function test_erasing_twice_changes_no_row_the_second_time(): void
    {
        $account = UserModel::factory()->create(['email' => 'eva@example.test', 'email_verified_at' => now()]);
        foreach ([[false, true], [false, false], [true, true]] as [$anonymous, $stillOpen]) {
            [$id, $opened] = $this->openTo([$account], [$this->ana(), new SurveyGuestDTO('guest-2', 'Eva', 'eva@example.test')], anonymous: $anonymous, verifiedLink: true);
            foreach ([Respondent::account($account->id), ...array_map(Respondent::guest(...), array_values($opened->guestTokens))] as $respondent) {
                $this->respond($id, $respondent, $this->answers(), ExampleFiles::incoming('q-file', ExampleFiles::photo()));
            }
            SurveyModel::query()->findOrFail($id->value)->update(['submitted_by' => $account->id, 'rejection_reason' => 'Eva no puso la fecha']);
            if (! $stillOpen) {
                $this->closeSurvey($id);
            }
        }
        $subjects = [PersonalDataSubject::forEmail('ana@example.test'), PersonalDataSubject::forAccount($account->id, 'eva@example.test')];
        $eraseAll = function () use ($subjects): void {
            foreach ($subjects as $subject) {
                $this->erase($subject);
                DB::transaction(fn () => $this->app->make(OrganizationPersonalDataSource::class)->eraseFor($subject));
            }
        };
        $untouched = $this->everyRow();

        $eraseAll();
        $before = $this->everyRow();
        $this->assertNotSame($untouched, $before);
        $this->travel(1)->day();
        $eraseAll();

        $this->assertSame($before, $this->everyRow());
    }

    public function test_the_copy_of_whoever_shares_their_name_says_they_answered_and_that_it_cannot_be_told_which(): void
    {
        [$id, $opened] = $this->openTo([], [new SurveyGuestDTO('guest-1', 'Luis', 'luis@example.test'), new SurveyGuestDTO('guest-2', 'Luis', 'otro@example.test'), new SurveyGuestDTO('guest-3', 'Luis', 'nada@example.test')]);
        $this->respond($id, Respondent::guest($opened->guestTokens['guest-1']), ['q-text' => 'Lo de uno']);
        $this->respond($id, Respondent::guest($opened->guestTokens['guest-2']), ['q-text' => 'Lo del otro']);
        // As they were before a response pointed at its recipient
        SurveyResponseModel::query()->update(['recipient_id' => null]);

        $export = $this->export('luis@example.test');

        $survey = $export->data['surveys'][0];
        $this->assertTrue($survey['answered']);
        $this->assertNull($survey['answered_on']);
        $this->assertSame([], $survey['answers']);
        $this->assertSame('Sí, pero no se puede distinguir tu respuesta de la de otra persona con el mismo nombre', $survey['note']);
        $this->assertSame($survey['note'], $export->records[0]->fields['Respondida']);
        $everything = (string) json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE);
        foreach (['Lo de uno', 'Lo del otro', 'otro@example.test'] as $other) {
            $this->assertStringNotContainsString($other, $everything);
        }

        $silent = $this->export('nada@example.test');
        $this->assertFalse($silent->data['surveys'][0]['answered']);
        $this->assertSame('No', $silent->records[0]->fields['Respondida']);
    }

    public function test_an_old_response_without_a_name_is_said_to_be_there(): void
    {
        [$id, $opened] = $this->openTo([], [], verifiedLink: true);
        $this->app->make(PublicLinkAccessService::class)->requestLink($id, (string) $opened->publicToken, 'ana@example.test');
        $this->respond($id, Respondent::guest((string) $this->recipient($id)->token), $this->answers());
        SurveyResponseModel::query()->update(['recipient_id' => null]);

        $export = $this->export('ana@example.test');

        $this->assertTrue($export->data['surveys'][0]['answered']);
        $this->assertSame('Sí, pero tu respuesta se guardó sin tu nombre y no se puede saber cuál es', $export->records[0]->fields['Respondida']);
    }

    public function test_nobody_gets_a_name_where_there_was_none(): void
    {
        [$id, $opened] = $this->openTo([], [], verifiedLink: true);
        $this->app->make(PublicLinkAccessService::class)->requestLink($id, (string) $opened->publicToken, 'ana@example.test');
        $this->respond($id, Respondent::guest((string) $this->recipient($id)->token), ['q-day' => 'o-1']);
        $names = fn (): array => $this->app->make(SurveyResultsQueryInterface::class)->voters($id, ['q-day'], VoterNames::PublicName);
        $this->assertSame([], $names());

        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));

        $this->assertSame([], $names());
        $response = SurveyResponseModel::query()->sole();
        $this->assertNull($response->guest_name);
        $this->assertTrue($response->person_removed);
    }

    public function test_a_guest_named_by_their_address_is_kept_without_a_name(): void
    {
        [$id, $opened] = $this->openTo([], [new SurveyGuestDTO('guest-1', ' Ana.Garcia@example.test ', 'ana@example.test'), new SurveyGuestDTO('guest-2', 'Luis @ mesa 2', 'luis@example.test')]);
        foreach ($opened->guestTokens as $token) {
            $this->respond($id, Respondent::guest($token), $this->answers());
        }

        $this->assertSame([null, 'Luis @ mesa 2'], SurveyRecipientModel::query()->orderBy('guest_reference')->pluck('guest_name')->all());
        $this->assertSame(1, SurveyResponseModel::query()->whereNull('guest_name')->count());
        $this->assertTrue($this->export('ana@example.test')->data['surveys'][0]['answered']);
    }

    public function test_closing_drops_a_name_that_was_an_address_and_still_finds_the_answers(): void
    {
        [$id, $token] = $this->openToAna();
        $this->respond($id, Respondent::guest($token), $this->answers());
        [$anonymous] = $this->openTo([], [$this->ana()], anonymous: true);
        SurveyRecipientModel::query()->update(['guest_name' => 'ana@example.test']);
        SurveyResponseModel::query()->update(['guest_name' => 'ana@example.test', 'recipient_id' => null]);

        $this->closeSurvey($id);
        $this->closeSurvey($anonymous);

        $this->assertStringNotContainsString('ana@example.test', implode('', $this->everyRow()));
        $this->assertNull($this->recipient($anonymous)->email_fingerprint, 'Nothing is left to find.');
        $this->assertSame('Me ha gustado', $this->export('ana@example.test')->records[0]->fields['¿Qué te ha parecido?']);
    }

    public function test_files_wait_for_the_commit(): void
    {
        [$id, $token] = $this->openToAna();
        $this->respond($id, Respondent::guest($token), $this->answers(), ExampleFiles::incoming('q-file', ExampleFiles::photo()));

        DB::beginTransaction();
        $this->personalDataSource()->eraseFor(PersonalDataSubject::forEmail('ana@example.test'));
        $this->assertCount(1, Storage::disk('local')->allFiles(), 'Nothing outside the database before the commit.');
        DB::rollBack();

        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertSame(1, SurveyAnswerFileModel::query()->count());
    }

    public function test_a_file_that_cannot_be_deleted_never_costs_the_erasure_and_waits_for_the_daily_sweep(): void
    {
        [$id, $token] = $this->openToAna();
        $this->respond($id, Respondent::guest($token), $this->answers(), ExampleFiles::incoming('q-file', ExampleFiles::photo()));
        $broken = $this->createStub(AnswerFileStoreInterface::class);
        $broken->method('discard')->willThrowException(new RuntimeException('The disk is gone.'));
        $this->app->instance(AnswerFileStoreInterface::class, $broken);

        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));

        $this->assertSame('Invitado/a', SurveyResponseModel::query()->sole()->guest_name);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->app->forgetInstance(AnswerFileStoreInterface::class);
        $this->travel(2)->days();
        $this->assertSame(1, $this->app->make(AnswerFileStoreInterface::class)->pruneOrphans(now()->subDay()->toDateTimeImmutable()));
    }

    /**
     * A new table or column has to say here what it holds of a person and who takes it away.
     */
    public function test_every_column_of_the_module_is_covered_or_holds_nobody(): void
    {
        $known = [
            // This source, named surveys only
            'surveys_answer_files' => ['id', 'survey_id', 'response_id', 'question_id', 'path', 'content_type', 'size', 'original_name'],
            // This source, named surveys only: the texts go, options, places, scales and dates stay
            'surveys_answers' => ['id', 'response_id', 'question_id', 'option_id', 'row_id', 'text_value', 'number_value'],
            // Organization source: the account's id stays
            'surveys_organizers' => ['id', 'survey_id', 'user_id'],
            // This source: a guest's hash goes, the account's id stays
            'surveys_participations' => ['id', 'survey_id', 'user_id', 'token_hash'],
            // Which activity ended, nobody's
            'surveys_pending_subject_ends' => ['id', 'subject_type', 'subject_id', 'created_at', 'updated_at'],
            // This source: everything of a guest goes, the account's id stays
            'surveys_recipients' => ['id', 'survey_id', 'user_id', 'guest_reference', 'guest_name', 'guest_email', 'token_hash', 'notified_at', 'reminded_at', 'token', 'source', 'email_fingerprint'],
            // This source, named surveys only
            'surveys_responses' => ['id', 'survey_id', 'submitted_on', 'user_id', 'guest_name', 'verified', 'recipient_id', 'person_removed'],
            // Organization source: the account's id stays
            'surveys_subject_end_choices' => ['id', 'subject_type', 'subject_id', 'mode', 'template_id', 'chosen_by', 'created_at', 'updated_at'],
            // Organization source: created_by, last_changed_by, submitted_by, reviewed_by and the
            // organizers' ids in subject_snapshot stay, rejection_reason goes. The rest is the survey's
            'surveys_surveys' => [
                'id', 'kind', 'title', 'description', 'definition', 'status', 'anonymous', 'results_settings', 'audience_type', 'audience_roles',
                'public_link_enabled', 'public_token_hash', 'template_id', 'subject_type', 'subject_id', 'subject_snapshot', 'audience_size',
                'reminder_hours_before', 'reminder_sent_at', 'opens_at', 'closes_at', 'closed_at', 'created_by', 'created_at', 'updated_at',
                'public_token', 'duration_days', 'unreviewed_changes', 'last_changed_by', 'rejection_reason', 'submitted_by',
                'submitted_for_review_at', 'reviewed_by', 'reviewed_at', 'scheduled_send_at', 'dismissed_at', 'subject_end_key',
                'subject_ended_at', 'send_on_end', 'send_delay_hours', 'public_link_mode', 'announce_in_channels', 'closing_summary',
                'chosen_slot_id', 'chosen_slot_at',
            ],
            // Organization source: the account's id stays
            'surveys_templates' => ['id', 'name', 'description', 'kind', 'definition', 'created_by', 'created_at', 'updated_at', 'catalog_key', 'uses'],
        ];

        $tables = collect(DB::connection()->getSchemaBuilder()->getTables())
            ->pluck('name')
            ->filter(static fn (string $table): bool => str_starts_with($table, 'surveys_'))
            ->sort()->values()->all();

        $this->assertSame(array_keys($known), $tables);
        foreach ($known as $table => $columns) {
            $this->assertEqualsCanonicalizing($columns, DB::connection()->getSchemaBuilder()->getColumnListing($table), $table);
        }
    }

    private function ana(): SurveyGuestDTO
    {
        return new SurveyGuestDTO('guest-1', 'Ana García', 'ana@example.test');
    }

    /**
     * @return array{SurveyId, string}
     */
    private function openToAna(bool $verifiedLink = false): array
    {
        [$id, $opened] = $this->openTo([], [$this->ana()], verifiedLink: $verifiedLink);

        return [$id, $opened->guestTokens['guest-1']];
    }

    /**
     * @return array<string, mixed>
     */
    private function answers(): array
    {
        return ['q-day' => ['option' => '__other__', 'other' => 'El domingo'], 'q-text' => 'Me ha gustado', 'q-date' => '2030-01-01'];
    }

    private function recipient(SurveyId $id): SurveyRecipientModel
    {
        return SurveyRecipientModel::query()->where('survey_id', $id->value)->sole();
    }

    /**
     * What the results count, apart from texts, files and names.
     *
     * @return array<string, mixed>
     */
    private function counts(SurveyId $id): array
    {
        $results = $this->app->make(ResultsService::class)->forPanel($id);
        $counts = ['responses' => $results->responses, 'audience' => $results->audienceSize, 'size' => SurveyModel::query()->findOrFail($id->value)->audience_size];
        foreach ($results->questions as $question) {
            $counts[$question->questionId] = [$question->answered, array_map(static fn ($bucket): array => [$bucket->key, $bucket->count], $question->buckets)];
        }

        return $counts;
    }

    private function export(string $email): PersonalDataExportDTO
    {
        return $this->personalDataSource()->exportFor(PersonalDataSubject::forEmail($email));
    }

    private function erase(PersonalDataSubject $subject): PersonalDataErasureOutcome
    {
        return DB::transaction(fn (): PersonalDataErasureOutcome => $this->personalDataSource()->eraseFor($subject)->outcome);
    }
}
