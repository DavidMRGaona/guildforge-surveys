<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Notifications;

use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Support\EscapesMarkdown;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Modules\Surveys\Notifications\EditableMails\SurveyInvitationEditableMail;
use Modules\Surveys\Notifications\EditableMails\SurveyReminderEditableMail;
use Modules\Surveys\Notifications\SurveyInvitation;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Time\UsesUtcStorage;

/**
 * The invitation and the reminder of a survey are two editable mails (surveys#174): the
 * association may change their subject, add its own text, a sign-off and extra buttons. The
 * answer button, which carries a guest's personal link, and the lines with data stay.
 */
final class SurveyInvitationEditableMailTest extends ModuleTestCase
{
    use UsesUtcStorage;

    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private const string SITE = 'Asociación de ejemplo';

    private const string TITLE = 'Encuesta de fin de temporada';

    private const string CLOSES_AT = '31/01/2027 20:00';

    private const string URL = 'https://example.test/encuestas/responder';

    public function test_both_mails_are_registered_under_their_own_key(): void
    {
        $registry = $this->app->make(EditableMailRegistryInterface::class);

        $invitation = $registry->find(SurveyInvitationEditableMail::KEY);
        $reminder = $registry->find(SurveyReminderEditableMail::KEY);

        $this->assertSame('surveys.invitation', $invitation?->key);
        $this->assertSame('surveys', $invitation->module);
        $this->assertSame('surveys.reminder', $reminder?->key);
        $this->assertSame('surveys', $reminder->module);
    }

    public function test_the_answer_button_is_never_editable(): void
    {
        foreach ([SurveyInvitationEditableMail::class, SurveyReminderEditableMail::class] as $class) {
            $mail = $this->app->make($class);

            $this->assertFalse($mail->slots()->mainButton);
            $this->assertTrue($mail->slots()->subject);
            $this->assertTrue($mail->slots()->body);
            $this->assertTrue($mail->slots()->signOff);
            $this->assertTrue($mail->slots()->extraButtons);
            $this->assertNull($mail->defaultMainButton());
        }
    }

    /**
     * @return array<string, array{bool, bool, bool, ?string}>
     */
    public static function versions(): array
    {
        $versions = [];
        foreach (['invitation' => false, 'reminder' => true] as $mail => $reminder) {
            foreach (['named' => false, 'anonymous' => true] as $privacy => $anonymous) {
                foreach (['account' => true, 'address' => false] as $recipient => $account) {
                    $versions["{$mail}, {$privacy}, {$recipient}"] = [$reminder, $anonymous, $account, self::CLOSES_AT];
                }
            }
            $versions["{$mail} without closing date"] = [$reminder, false, true, null];
        }

        return $versions;
    }

    #[DataProvider('versions')]
    public function test_not_customized_mail_is_unchanged(bool $reminder, bool $anonymous, bool $account, ?string $closesAt): void
    {
        $notifiable = $account ? UserModel::factory()->create(['name' => 'John']) : (new AnonymousNotifiable)->route('mail', 'guest@example.test');

        $sent = $this->invitation(reminder: $reminder, anonymous: $anonymous, closesAt: $closesAt)->toMail($notifiable);

        // What the mail was before it became editable
        $key = $reminder ? 'reminder' : 'invitation';
        $before = (new MailMessage)
            ->subject(__("surveys::emails.{$key}.subject", ['title' => self::TITLE, 'site' => self::SITE]))
            ->greeting(__('surveys::emails.greeting'))
            ->line(__("surveys::emails.{$key}.intro", ['title' => EscapesMarkdown::escape(self::TITLE), 'site' => EscapesMarkdown::escape(self::SITE)]))
            ->when($closesAt !== null, fn (MailMessage $mail): MailMessage => $mail->line(__('surveys::emails.closes_at', ['date' => $closesAt])))
            ->line(__($anonymous ? 'surveys::emails.anonymous' : 'surveys::emails.named'))
            ->action(__('surveys::emails.answer'), self::URL);

        $this->assertSame($before->subject, $sent->subject);
        $this->assertSame((string) $before->render(), (string) $sent->render());
    }

    public function test_customized_invitation_adds_its_text_and_keeps_the_lines_with_data(): void
    {
        $this->save(SurveyInvitationEditableMail::KEY, new MailContentDocument(
            subject: '{{site}} quiere saber tu opinión: {{title}}',
            body: '<p>Con tus respuestas preparamos la próxima temporada de <span data-type="mergeTag" data-id="site"></span>. Cierra el <span data-type="mergeTag" data-id="closes_at"></span>.</p>',
            signOff: 'Gracias por tu tiempo',
            mainButton: null,
            extraButtons: [new MailButton('Normas de la asociación', 'https://example.test/normas')],
            fingerprint: '',
        ));

        $mail = $this->invitation()->toMail(UserModel::factory()->create(['name' => 'John']));
        $html = (string) $mail->render();
        $text = $this->text($mail);

        $this->assertSame(self::SITE.' quiere saber tu opinión: '.self::TITLE, $mail->subject);
        $this->assertStringContainsString('Con tus respuestas preparamos la próxima temporada de '.self::SITE.'. Cierra el '.self::CLOSES_AT.'.', $html);
        $this->assertStringContainsString('Gracias por tu tiempo', $html);
        $this->assertStringContainsString('https://example.test/normas', $html);
        // The lines with data and the answer button stay
        $this->assertStringContainsString(e(__('surveys::emails.closes_at', ['date' => self::CLOSES_AT])), $html);
        $this->assertStringContainsString(e(__('surveys::emails.named')), $html);
        $this->assertStringContainsString('"'.self::TITLE.'"', $html);
        $this->assertStringContainsString('href="'.self::URL.'"', $html);
        $this->assertStringContainsString(__('surveys::emails.answer'), $text);
    }

    public function test_each_mail_keeps_its_own_customization(): void
    {
        $this->save(SurveyInvitationEditableMail::KEY, new MailContentDocument('Solo la invitación', null, null, null, [], ''));

        $reminder = $this->invitation(reminder: true)->toMail(UserModel::factory()->create());

        $this->assertSame(__('surveys::emails.reminder.subject', ['title' => self::TITLE]), $reminder->subject);
    }

    public function test_a_stored_main_button_never_replaces_the_answer_link(): void
    {
        $this->save(SurveyReminderEditableMail::KEY, new MailContentDocument(null, null, null, new MailButton('Otra cosa', 'https://example.test/otra'), [], ''));

        $html = (string) $this->invitation(reminder: true)->toMail(UserModel::factory()->create())->render();

        $this->assertStringContainsString('href="'.self::URL.'"', $html);
        $this->assertStringContainsString(__('surveys::emails.answer'), $html);
        $this->assertStringNotContainsString('https://example.test/otra', $html);
    }

    #[DataProvider('nameless')]
    public function test_the_name_is_empty_for_anonymous_surveys_and_addresses(bool $anonymous, bool $account): void
    {
        $this->save(SurveyInvitationEditableMail::KEY, new MailContentDocument(null, '<p>Hola, [<span data-type="mergeTag" data-id="name"></span>]</p>', null, null, [], ''));
        $notifiable = $account ? UserModel::factory()->create(['name' => 'John']) : (new AnonymousNotifiable)->route('mail', 'guest@example.test');

        $html = (string) $this->invitation(anonymous: $anonymous)->toMail($notifiable)->render();

        $this->assertStringContainsString('Hola, []', $html);
        $this->assertStringNotContainsString('John', $html);
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function nameless(): array
    {
        return [
            'anonymous survey, account' => [true, true],
            'named survey, address' => [false, false],
            'anonymous survey, address' => [true, false],
        ];
    }

    public function test_a_named_survey_to_an_account_names_the_person(): void
    {
        $this->save(SurveyInvitationEditableMail::KEY, new MailContentDocument(null, '<p>Hola, <span data-type="mergeTag" data-id="name"></span></p>', null, null, [], ''));

        $html = (string) $this->invitation()->toMail(UserModel::factory()->create(['name' => 'John']))->render();

        $this->assertStringContainsString('Hola, John', $html);
    }

    public function test_values_stay_literal(): void
    {
        $this->save(SurveyInvitationEditableMail::KEY, new MailContentDocument('{{title}}', '<p>Sobre <span data-type="mergeTag" data-id="title"></span></p>', null, null, [], ''));

        $mail = (new SurveyInvitation('<b>Mesa</b> *uno*', self::URL, null, false, false, self::SITE))->toMail(UserModel::factory()->create());
        $html = (string) $mail->render();

        $this->assertSame('<b>Mesa</b> *uno*', $mail->subject);
        $this->assertStringContainsString('Sobre &lt;b&gt;Mesa&lt;/b&gt; *uno*', $html);
        $this->assertStringNotContainsString('<b>Mesa</b>', $html);
    }

    public function test_defaults_follow_the_mail(): void
    {
        $invitation = $this->app->make(SurveyInvitationEditableMail::class);
        $reminder = $this->app->make(SurveyReminderEditableMail::class);

        $this->assertSame(__('surveys::emails.invitation.subject', ['title' => '{{title}}']), $invitation->defaultSubject());
        $this->assertSame(__('surveys::emails.reminder.subject', ['title' => '{{title}}']), $reminder->defaultSubject());
        // The mail has no general lines: the association's text only adds
        $this->assertSame('', $invitation->defaultBody());
        $this->assertSame('', $invitation->defaultSignOff());
        $this->assertSame(
            ['name' => true, 'site' => false, 'title' => false, 'closes_at' => true],
            collect($invitation->placeholders())->mapWithKeys(fn ($placeholder): array => [$placeholder->name => $placeholder->mayBeEmpty])->all(),
        );
    }

    public function test_preview_draws_every_version_without_storing_anything(): void
    {
        $mail = $this->app->make(SurveyReminderEditableMail::class);
        $sampleName = __('surveys::emails.editable.sample_name');
        $document = new MailContentDocument('Asunto sin guardar', '<p>Hola, <span data-type="mergeTag" data-id="name"></span></p>', null, null, [], '');

        $this->assertSame(['named_account', 'named_address', 'anonymous_account', 'anonymous_address'], array_keys($mail->variants()));

        $named = $mail->preview($document, 'named_account');
        $this->assertSame('Asunto sin guardar', $named->subject);
        $this->assertStringContainsString('Hola, '.$sampleName, (string) $named->render());
        $this->assertStringContainsString(route('surveys.respond', SurveyInvitationEditableMail::SAMPLE_SURVEY_ID), (string) $named->render());

        $address = (string) $mail->preview($document, 'named_address')->render();
        $this->assertStringNotContainsString($sampleName, $address);
        $this->assertStringContainsString('/'.SurveyInvitationEditableMail::SAMPLE_SURVEY_ID.'/', $address);

        $anonymous = (string) $mail->preview(null, 'anonymous_account')->render();
        $this->assertStringNotContainsString($sampleName, $anonymous);
        $this->assertStringContainsString(e(__('surveys::emails.anonymous')), $anonymous);
        $this->assertStringContainsString(e(__('surveys::emails.editable.sample_title')), $anonymous);

        $this->assertNotNull($mail->preview(null, null)->subject);
        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find(SurveyReminderEditableMail::KEY));
    }

    public function test_preview_closes_at_eight_in_the_evening_on_the_sites_clock(): void
    {
        // Stored in UTC, shown in Madrid (the default display zone): one hour apart in winter
        $this->useUtcStorage();
        $this->travelTo(new DateTimeImmutable('2027-01-10 12:00:00', new DateTimeZone('UTC')));

        $html = (string) $this->app->make(SurveyInvitationEditableMail::class)->preview(null, null)->render();

        $this->assertStringContainsString(e(__('surveys::emails.closes_at', ['date' => '17/01/2027 20:00'])), $html);
    }

    private function invitation(bool $reminder = false, bool $anonymous = false, ?string $closesAt = self::CLOSES_AT): SurveyInvitation
    {
        return new SurveyInvitation(self::TITLE, self::URL, $closesAt, $anonymous, $reminder, self::SITE);
    }

    private function save(string $key, MailContentDocument $document): void
    {
        $this->app->make(MailContentStoreInterface::class)->save($key, $document);
    }

    private function text(MailMessage $mail): string
    {
        return (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
    }
}
