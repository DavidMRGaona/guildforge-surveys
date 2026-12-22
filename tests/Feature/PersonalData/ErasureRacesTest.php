<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\PersonalData;

use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\DTOs\SurveyGuestDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Modules\Surveys\Application\Contracts\SurveyNotifierInterface;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Services\PublicLinkAccessService;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Exceptions\NotInvitedException;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Filament\Resources\SurveyResource;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\EditSurvey;
use Modules\Surveys\Filament\Resources\SurveyResource\Pages\ViewSurveyResults;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Repositories\EloquentSurveyRepository;
use Modules\Surveys\Infrastructure\PersonalData\OrganizationPersonalDataSource;
use Modules\Surveys\Infrastructure\PersonalData\ParticipationPersonalDataSource;
use Modules\Surveys\Tests\Support\BuildsPersonalData;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use ReflectionClass;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Something reads a person's data, an erasure is committed, and then it saves: what was erased
 * must not come back. Everything that writes it holds the survey's row, as the erasure does, and
 * reads once it has it.
 */
final class ErasureRacesTest extends ModuleTestCase
{
    use BuildsPersonalData;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private bool $locked = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
    }

    public function test_opening_a_survey_never_brings_back_a_guest_erased_meanwhile(): void
    {
        Notification::fake();
        [$opened] = $this->openTo([], []);
        SurveyModel::query()->whereKey($opened->value)->update(['status' => 'draft', 'opens_at' => null]);
        ExampleThingSource::$audience = new SurveyAudienceDTO([], [$this->ana()]);

        // The activity forgets its guest in the same transaction as the survey
        $this->meanwhile(static function (): void {
            ExampleThingSource::$audience = SurveyAudienceDTO::empty();
        });
        $this->app->make(SurveyLifecycleService::class)->open($opened);

        $this->assertSame(0, SurveyRecipientModel::query()->count());
        $this->assertSame(0, SurveyModel::query()->findOrFail($opened->value)->audience_size);
    }

    public function test_an_answer_that_waited_for_the_erasure_is_refused(): void
    {
        [$id, $opened] = $this->openTo([], [$this->ana()]);
        $this->meanwhile(fn () => $this->eraseAna());

        try {
            $this->respond($id, Respondent::guest($opened->guestTokens['guest-1']), ['q-text' => 'Soy Ana']);
            $this->fail('Their link no longer works.');
        } catch (NotInvitedException) {
            $this->assertSame(0, SurveyResponseModel::query()->count());
        }
    }

    public function test_closing_a_survey_leaves_no_fingerprint_of_a_guest_erased_meanwhile(): void
    {
        [$id] = $this->openTo([], [$this->ana()]);
        $this->meanwhile(fn () => $this->eraseAna());

        $this->closeSurvey($id);

        $recipient = SurveyRecipientModel::query()->sole();
        $this->assertNull($recipient->email_fingerprint);
        $this->assertNull($recipient->guest_name);
    }

    public function test_asking_for_a_link_while_the_survey_closes_keeps_no_address(): void
    {
        Notification::fake();
        [$id, $opened] = $this->openTo([], [], verifiedLink: true);
        $this->meanwhile(function () use ($id): void {
            $this->closeSurvey($id);
        });

        $this->app->make(PublicLinkAccessService::class)->requestLink($id, (string) $opened->publicToken, 'ana@example.test');

        $this->assertSame(0, SurveyRecipientModel::query()->count());
        Notification::assertNothingSent();
    }

    public function test_a_guest_erased_while_invitations_go_out_gets_none(): void
    {
        config(['mail.default' => 'array', 'queue.default' => 'sync']);
        [$id] = $this->openTo([], [$this->ana(), new SurveyGuestDTO('guest-2', 'Luis', 'luis@example.test')]);
        $sent = [];
        Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$sent): void {
            $address = $event->notifiable->routeNotificationFor('mail');
            $sent[] = $address;
            // The other one leaves while the first mail is on its way
            foreach (array_diff(['ana@example.test', 'luis@example.test'], [$address]) as $other) {
                $this->erase(PersonalDataSubject::forEmail($other));
            }
        });

        $this->app->make(SurveyNotifierInterface::class)->notifyOpened($id);

        $this->assertCount(1, array_unique($sent));
        $this->assertNull(SurveyRecipientModel::query()->whereNull('guest_email')->sole()->notified_at);
    }

    /**
     * Saving a survey writes its whole row, the reason it was rejected for included.
     */
    public function test_no_save_of_a_survey_brings_back_an_erased_reason(): void
    {
        $this->registerOnAdminPanel([SurveyResource::class]);
        $this->actingAsPanelAdmin();
        $lifecycle = $this->app->make(...);
        $saves = [
            'opened again' => ['draft', static fn (SurveyId $id) => $lifecycle(SurveyLifecycleService::class)->open($id)],
            'link renewed' => ['open', static fn (SurveyId $id) => $lifecycle(SurveyLifecycleService::class)->renewPublicLink($id)],
            'edited in the panel' => ['draft', static fn (SurveyId $id) => Livewire::test(EditSurvey::class, ['record' => $id->value])->fillForm(['title' => 'Otro título'])->call('save')->assertHasNoFormErrors()],
            'results configured' => ['open', static fn (SurveyId $id) => Livewire::test(ViewSurveyResults::class, ['record' => $id->value])->callAction('configure_results', data: ['chart_types' => [], 'hidden_question_ids' => ['q-text']])->assertHasNoActionErrors()],
        ];

        foreach ($saves as $name => [$status, $save]) {
            $this->app->offsetUnset(SurveyRepositoryInterface::class);
            $this->app->bind(SurveyRepositoryInterface::class, EloquentSurveyRepository::class);
            $user = UserModel::factory()->create();
            [$id] = $this->openTo([], [], verifiedLink: true);
            SurveyModel::query()->findOrFail($id->value)->update(['status' => $status, 'submitted_by' => $user->id, 'rejection_reason' => 'Ana no puso la fecha']);
            $this->meanwhile(fn () => DB::transaction(fn () => $this->app->make(OrganizationPersonalDataSource::class)->eraseFor(PersonalDataSubject::forAccount($user->id))));

            $save($id);

            $this->assertSame('Motivo retirado', SurveyModel::query()->findOrFail($id->value)->rejection_reason, $name);
        }
    }

    /**
     * The erasure waits for no survey it cannot see yet: one that never opened may be taking its
     * guests from the activity right now, so it is held too.
     */
    public function test_erasing_an_address_holds_the_surveys_about_to_open(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('SQLite has no row locks.');
        }

        [$draft] = $this->openTo([], []);
        SurveyModel::query()->whereKey($draft->value)->update(['status' => 'draft', 'opens_at' => null]);
        DB::enableQueryLog();

        $this->eraseAna();

        $held = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_ends_with($query['query'], 'for update') && in_array($draft->value, $query['bindings'], true));
        $this->assertNotSame([], $held);
    }

    /**
     * Two people who share surveys, erased at once: every survey of a person is held in one go and
     * in the same order, whatever they are in it, so neither erasure waits for the other.
     */
    public function test_an_erasure_holds_every_survey_at_once_and_in_order(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('SQLite has no row locks.');
        }

        $account = UserModel::factory()->create(['email' => 'ana@example.test', 'email_verified_at' => now()]);
        $ids = [$this->openTo([], [$this->ana()])[0]->value, $this->openTo([$account], [])[0]->value];
        $ids[] = $this->openTo([], [])[0]->value;
        SurveyModel::query()->findOrFail($ids[2])->update(['reviewed_by' => $account->id, 'rejection_reason' => 'Falta la fecha']);
        sort($ids);
        $subject = PersonalDataSubject::forAccount($account->id, 'ana@example.test');
        DB::enableQueryLog();

        // As the core does it, with the sources in its own order
        $this->app->make(PersonalDataReaderInterface::class)->eraseFor($subject);

        $locks = array_values(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], '"surveys_surveys"') && str_ends_with($query['query'], 'for update')));
        $this->assertSame($ids, $locks[0]['bindings']);
        $this->assertStringContainsString('order by "id" asc', $locks[0]['query']);
    }

    /**
     * Runs once, as another process that commits at the worst moment: before whoever takes the
     * survey's lock reads it, or right before the write of whoever never took it.
     */
    private function meanwhile(Closure $commit): void
    {
        $this->locked = false;
        $done = false;
        $once = static function () use (&$done, $commit): void {
            if (! $done) {
                $done = true;
                $commit();
            }
        };
        $real = $this->app->make(SurveyRepositoryInterface::class);
        $repository = $this->createStub(SurveyRepositoryInterface::class);
        foreach (new ReflectionClass(SurveyRepositoryInterface::class)->getMethods() as $method) {
            $name = $method->getName();
            $repository->method($name)->willReturnCallback(function (mixed ...$arguments) use ($real, $name, $once): mixed {
                if ($name === 'findForUpdate') {
                    $once();
                    $this->locked = true;
                } elseif ($name === 'save' && ! $this->locked) {
                    $once();
                }

                return $real->{$name}(...$arguments);
            });
        }
        $this->app->instance(SurveyRepositoryInterface::class, $repository);
        SurveyRecipientModel::creating(function () use ($once): void {
            if (! $this->locked) {
                $once();
            }
        });
    }

    private function ana(): SurveyGuestDTO
    {
        return new SurveyGuestDTO('guest-1', 'Ana García', 'ana@example.test');
    }

    private function eraseAna(): void
    {
        $this->erase(PersonalDataSubject::forEmail('ana@example.test'));
    }

    private function erase(PersonalDataSubject $subject): void
    {
        DB::transaction(fn () => $this->app->make(ParticipationPersonalDataSource::class)->eraseFor($subject));
    }
}
