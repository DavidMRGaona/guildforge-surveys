<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Console;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Surveys\DTOs\SurveyGuestDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Services\PublicLinkAccessService;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Console\Commands\AnonymizeGuestsCommand;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;
use Modules\Surveys\Tests\Support\BuildsPersonalData;
use Modules\Surveys\Tests\Support\ExampleFiles;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * Guests lose their data the chosen days after their survey ends.
 */
final class AnonymizeGuestsCommandTest extends ModuleTestCase
{
    use BuildsPersonalData;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Notification::fake();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
        $this->app->make(Kernel::class)->registerCommand($this->app->make(AnonymizeGuestsCommand::class));
        $this->retention(FakeRetentionPolicy::defaults());
    }

    public function test_only_guests_of_surveys_closed_longer_ago_than_the_period_go(): void
    {
        $past = $this->answeredByAna();
        $this->closeSurvey($past);
        $this->travel(5)->days();
        $recent = $this->answeredByAna();
        $this->closeSurvey($recent);
        $this->travel(86)->days();

        $this->runCommand();

        $this->assertAnonymous($past);
        $this->assertNamed($recent);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_the_period_is_the_one_chosen_in_the_panel(): void
    {
        $this->retention(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::GuestAnonymization, 30));
        $id = $this->answeredByAna();
        $this->closeSurvey($id);
        $this->travel(31)->days();

        $this->runCommand();

        $this->assertAnonymous($id);
    }

    public function test_nothing_is_touched_while_the_period_is_off_or_cannot_be_read(): void
    {
        $id = $this->answeredByAna();
        $this->closeSurvey($id);
        $this->travel(5)->years();

        $this->retention(FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization));
        $this->runCommand();
        $this->assertNamed($id);

        $this->retention(FakeRetentionPolicy::failing());
        $this->runCommand();
        $this->assertNamed($id);
    }

    public function test_a_survey_left_waiting_for_review_counts_from_its_closing_date(): void
    {
        $id = $this->answeredByAna();
        SurveyModel::query()->findOrFail($id->value)->update(['status' => 'pending_review']);

        $this->travel(96)->days();
        $this->runCommand();
        $this->assertNamed($id);

        $this->travel(2)->days();
        $this->runCommand();
        $this->assertAnonymous($id);
    }

    public function test_in_a_survey_that_never_closes_each_guest_has_a_year_of_their_own(): void
    {
        [$id, $opened] = $this->openTo([], [], verifiedLink: true, neverCloses: true);
        $access = $this->app->make(PublicLinkAccessService::class);
        $access->requestLink($id, (string) $opened->publicToken, 'ana@example.test');
        $ana = $this->byAddress($id, 'ana@example.test');
        $this->respond($id, Respondent::guest((string) $ana->token), ['q-text' => 'Lo de Ana']);
        $access->requestLink($id, (string) $opened->publicToken, 'eva@example.test');
        $eva = $this->byAddress($id, 'eva@example.test');

        // Eva asks for her link again half a year later: her year starts then
        $this->travel(200)->days();
        $access->requestLink($id, (string) $opened->publicToken, 'eva@example.test');
        $access->requestLink($id, (string) $opened->publicToken, 'luis@example.test');

        $this->travel(254)->days();
        $this->runCommand();
        $this->assertNotNull($ana->refresh()->guest_email, 'A year and 90 days have not passed.');

        $this->travel(2)->days();
        $this->runCommand();
        $this->assertNull($ana->refresh()->guest_email);
        $this->assertNull($ana->token_hash);
        $this->assertNotNull($eva->refresh()->guest_email);
        $this->assertSame('', SurveyAnswerModel::query()->sole()->text_value);

        // Still open, and Ana cannot answer again
        Notification::fake();
        $access->requestLink($id, (string) $opened->publicToken, 'ana@example.test');
        Notification::assertNothingSent();
        $this->assertSame(SubmissionService::STATE_OPEN, $this->app->make(SubmissionService::class)->stateFor($id, Respondent::guest((string) $eva->token)));
    }

    public function test_a_late_answer_puts_the_year_off(): void
    {
        [$id, $opened] = $this->openTo([], [$this->ana()], neverCloses: true);
        $this->travel(300)->days();
        $this->respond($id, Respondent::guest($opened->guestTokens['guest-1']), ['q-text' => 'Tarde pero bien']);

        $this->travel(200)->days();
        $this->runCommand();
        $this->assertNamed($id);

        // A calendar year, a leap one maybe, and the 90 days
        $this->travel(258)->days();
        $this->runCommand();
        $this->assertAnonymous($id);
    }

    public function test_accounts_and_anonymous_answers_stay_and_guests_from_before_the_update_go(): void
    {
        $user = UserModel::factory()->create();
        [$named, $opened] = $this->openTo([$user], [$this->ana()]);
        $this->respond($named, Respondent::account($user->id), ['q-text' => 'Lo de la cuenta']);
        $this->respond($named, Respondent::guest($opened->guestTokens['guest-1']), ['q-text' => 'Lo de Ana']);
        [$anonymous, $openedAnonymous] = $this->openTo([], [$this->ana()], anonymous: true);
        $this->respond($anonymous, Respondent::guest($openedAnonymous->guestTokens['guest-1']), ['q-text' => 'Sin nombre']);
        $this->closeSurvey($named);
        $this->closeSurvey($anonymous);
        // As they were before the module kept either
        SurveyResponseModel::query()->update(['recipient_id' => null]);
        SurveyRecipientModel::query()->update(['email_fingerprint' => null]);
        $this->travel(91)->days();

        $this->runCommand();

        $this->assertAnonymous($named);
        $this->assertNull(SurveyRecipientModel::query()->where('survey_id', $anonymous->value)->sole()->guest_name);
        $texts = SurveyAnswerModel::query()->pluck('text_value')->sort()->values()->all();
        $this->assertSame(['', 'Lo de la cuenta', 'Sin nombre'], $texts);
        $this->assertSame($user->id, SurveyResponseModel::query()->whereNotNull('user_id')->sole()->user_id);
    }

    public function test_a_survey_that_fails_does_not_stop_the_rest_and_the_log_names_nobody(): void
    {
        $broken = $this->answeredByAna();
        $this->closeSurvey($broken);
        $done = $this->answeredByAna();
        $this->closeSurvey($done);
        SurveyModel::query()->findOrFail($broken->value)->update(['definition' => ['sections' => 'ana@example.test']]);
        $this->travel(91)->days();
        $log = Log::spy();

        $this->runCommand();

        $this->assertNamed($broken);
        $this->assertAnonymous($done);
        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => array_keys($context) === ['survey_id', 'exception'] && $context['survey_id'] === $broken->value);
        $log->shouldHaveReceived('info')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['anonymized' => 1]);
    }

    public function test_it_finds_nothing_to_do_the_next_day(): void
    {
        $id = $this->answeredByAna();
        $this->closeSurvey($id);
        $this->travel(91)->days();
        $this->runCommand();
        $log = Log::spy();

        $this->travel(1)->day();
        $this->runCommand();

        $log->shouldNotHaveReceived('info');
    }

    public function test_a_response_already_done_that_got_its_guest_back_is_cleaned_again(): void
    {
        $id = $this->answeredByAna();
        $this->closeSurvey($id);
        $this->travel(91)->days();
        $this->runCommand();
        SurveyResponseModel::query()->update(['guest_name' => 'Ana García']);
        SurveyAnswerModel::query()->where('question_id', 'q-text')->update(['text_value' => 'Lo de Ana']);
        SurveyRecipientModel::query()->update(['guest_name' => 'Ana García', 'guest_email' => encrypt('ana@example.test', false)]);

        $this->travel(1)->day();
        $this->runCommand();

        $this->assertAnonymous($id);
        $this->assertNull(SurveyRecipientModel::query()->sole()->guest_email);
        $this->assertSame('', SurveyAnswerModel::query()->where('question_id', 'q-text')->sole()->text_value);

        // Its name is right and its text is not
        SurveyAnswerModel::query()->where('question_id', 'q-text')->update(['text_value' => 'Lo de Ana']);
        $this->runCommand();
        $this->assertSame('', SurveyAnswerModel::query()->where('question_id', 'q-text')->sole()->text_value);
    }

    public function test_the_command_is_scheduled_once_a_day(): void
    {
        $events = array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'surveys:anonymize-guests'),
        );

        $this->assertCount(1, $events);
        $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', array_first($events)->expression);
    }

    private function ana(): SurveyGuestDTO
    {
        return new SurveyGuestDTO('guest-1', 'Ana García', 'ana@example.test');
    }

    private function answeredByAna(): SurveyId
    {
        [$id, $opened] = $this->openTo([], [$this->ana()]);
        $this->respond($id, Respondent::guest($opened->guestTokens['guest-1']), ['q-text' => 'Lo de Ana'], ExampleFiles::incoming('q-file', ExampleFiles::photo()));

        return $id;
    }

    private function byAddress(SurveyId $id, string $email): SurveyRecipientModel
    {
        return SurveyRecipientModel::query()->where('survey_id', $id->value)->get()
            ->firstOrFail(static fn (SurveyRecipientModel $recipient): bool => $recipient->guest_email === $email);
    }

    private function retention(FakeRetentionPolicy $policy): void
    {
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }

    private function runCommand(): void
    {
        $this->artisanCommand('surveys:anonymize-guests')->assertSuccessful()->run();
    }

    private function assertAnonymous(SurveyId $id): void
    {
        $recipient = SurveyRecipientModel::query()->where('survey_id', $id->value)->whereNull('user_id')->sole();
        $this->assertNull($recipient->guest_name);
        $this->assertNull($recipient->token_hash);
        $this->assertSame('Invitado/a', SurveyResponseModel::query()->where('survey_id', $id->value)->whereNull('user_id')->sole()->guest_name);
    }

    private function assertNamed(SurveyId $id): void
    {
        $this->assertSame('Ana García', SurveyRecipientModel::query()->where('survey_id', $id->value)->sole()->guest_name);
        $this->assertSame('Ana García', SurveyResponseModel::query()->where('survey_id', $id->value)->sole()->guest_name);
    }
}
