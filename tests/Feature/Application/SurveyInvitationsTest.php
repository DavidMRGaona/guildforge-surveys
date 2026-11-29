<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Application;

use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\DTOs\SurveyGuestDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Modules\Surveys\Application\Contracts\SurveyNotifierInterface;
use Modules\Surveys\Application\DTOs\OpenedSurveyDTO;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyRecipientModel;
use Modules\Surveys\Notifications\SurveyInvitation;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use Tests\Support\Modules\ModuleTestCase;

final class SurveyInvitationsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private UserModel $player;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
        $this->player = UserModel::factory()->create(['name' => 'Persona de ejemplo']);
        ExampleThingSource::$audience = new SurveyAudienceDTO([$this->player->id], [new SurveyGuestDTO('guest-1', 'Invitada', 'invitada@example.test')]);
    }

    public function test_opening_mails_accounts_and_guests_with_their_own_link(): void
    {
        [$id, $opened] = $this->open('Valora la partida');

        Notification::assertSentTo($this->player, SurveyInvitation::class, fn (SurveyInvitation $mail): bool => $mail->url === route('surveys.respond', $id->value) && ! $mail->reminder);
        Notification::assertSentOnDemand(SurveyInvitation::class, fn (SurveyInvitation $mail, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'invitada@example.test'
            && $mail->url === route('surveys.guest', [$id->value, $opened->guestTokens['guest-1']]));
    }

    public function test_the_mail_escapes_the_survey_title_and_names_the_site(): void
    {
        $this->open('Mesa *especial* [beta]');

        Notification::assertSentTo($this->player, SurveyInvitation::class, function (SurveyInvitation $mail): bool {
            $message = $mail->toMail($this->player);
            $text = implode("\n", $message->introLines);

            return str_contains($text, 'Mesa \*especial\* \[beta\]')
                && str_contains((string) $message->subject, 'Mesa *especial* [beta]')
                && $message->actionUrl === $mail->url;
        });
    }

    public function test_the_queued_mail_is_encrypted_because_it_carries_the_guest_link(): void
    {
        $this->assertContains(ShouldBeEncrypted::class, class_implements(SurveyInvitation::class));
    }

    public function test_sending_again_mails_nobody_twice(): void
    {
        [$id] = $this->open('Valora la partida');

        $this->app->make(SurveyNotifierInterface::class)->notifyOpened($id);

        Notification::assertSentToTimes($this->player, SurveyInvitation::class, 1);
        Notification::assertSentOnDemandTimes(SurveyInvitation::class, 1);
    }

    public function test_an_account_anonymised_before_sending_gets_nothing(): void
    {
        [$id] = $this->open('Valora la partida', notify: false);
        $this->player->update(['anonymized_at' => now()]);

        $this->app->make(SurveyNotifierInterface::class)->notifyOpened($id);

        Notification::assertNotSentTo($this->player, SurveyInvitation::class);
    }

    public function test_only_whoever_the_invitation_can_reach_is_claimed(): void
    {
        $deactivated = UserModel::factory()->create();
        ExampleThingSource::$audience = new SurveyAudienceDTO(
            [$this->player->id, $deactivated->id],
            [new SurveyGuestDTO('guest-1', 'Invitada', 'invitada@example.test')],
        );
        [$id] = $this->open('Valora la partida', notify: false);
        $this->player->update(['anonymized_at' => now()]);
        $deactivated->delete();

        $this->app->make(SurveyNotifierInterface::class)->notifyOpened($id);

        // Never marked as told: the organizer's count of who was told reads this column
        $this->assertNull($this->recipient($id, $this->player->id)->notified_at);
        $this->assertNull($this->recipient($id, $deactivated->id)->notified_at);
        $this->assertNotNull($this->guest($id)->notified_at);
        Notification::assertSentOnDemandTimes(SurveyInvitation::class, 1);
    }

    public function test_a_guest_without_address_or_link_is_never_claimed(): void
    {
        [$id] = $this->open('Valora la partida', notify: false);
        SurveyRecipientModel::query()->where('survey_id', $id->value)->whereNull('user_id')->update(['guest_email' => null]);

        $this->app->make(SurveyNotifierInterface::class)->notifyOpened($id);

        $this->assertNull($this->guest($id)->notified_at);
        $this->assertNotNull($this->recipient($id, $this->player->id)->notified_at);
        Notification::assertSentOnDemandTimes(SurveyInvitation::class, 0);
    }

    public function test_reminders_claim_only_whoever_they_can_reach(): void
    {
        $deactivated = UserModel::factory()->create();
        $kept = UserModel::factory()->create();
        ExampleThingSource::$audience = new SurveyAudienceDTO(
            [$this->player->id, $deactivated->id, $kept->id],
            [new SurveyGuestDTO('guest-1', 'Invitada', 'invitada@example.test')],
        );
        [$id] = $this->open('Valora la partida');
        $this->player->update(['anonymized_at' => now()]);
        $deactivated->delete();

        $this->app->make(SurveyNotifierInterface::class)->remindPending($id);

        $this->assertNull($this->recipient($id, $this->player->id)->reminded_at);
        $this->assertNull($this->recipient($id, $deactivated->id)->reminded_at);
        $this->assertNotNull($this->recipient($id, $kept->id)->reminded_at);
        $this->assertNotNull($this->guest($id)->reminded_at);
        Notification::assertSentTo($kept, SurveyInvitation::class, fn (SurveyInvitation $mail): bool => $mail->reminder);
    }

    private function recipient(SurveyId $id, string $userId): SurveyRecipientModel
    {
        return SurveyRecipientModel::query()->where('survey_id', $id->value)->where('user_id', $userId)->firstOrFail();
    }

    private function guest(SurveyId $id): SurveyRecipientModel
    {
        return SurveyRecipientModel::query()->where('survey_id', $id->value)->where('guest_reference', 'guest-1')->firstOrFail();
    }

    /**
     * @return array{SurveyId, OpenedSurveyDTO}
     */
    private function open(string $title, bool $notify = true): array
    {
        $lifecycle = $this->app->make(SurveyLifecycleService::class);
        $id = $lifecycle->createForSubject(
            ExampleThingSource::TYPE,
            'thing-1',
            $title,
            SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
            anonymous: true,
            closesAt: now()->addDays(7)->toDateTimeImmutable(),
        );

        return [$id, $lifecycle->open($id, notify: $notify)];
    }
}
