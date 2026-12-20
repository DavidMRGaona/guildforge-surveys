<?php

declare(strict_types=1);

namespace Modules\Surveys\Notifications\EditableMails;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailSlotsDTO;
use App\Application\Mail\Content\DTOs\MailPlaceholderDTO;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Modules\Surveys\Notifications\SurveyInvitation;

/**
 * The invitation and the reminder of a survey as editable mails (surveys#174). Both come from
 * SurveyInvitation and offer the same parts: the subject, a text of the association's own (the
 * mail has no general lines, so it only adds), a sign-off and extra buttons. The answer button
 * carries a guest's personal link, so it stays the module's; so do the lines with data (the
 * survey's title, its closing date and whether it is anonymous).
 */
abstract readonly class AbstractSurveyInvitationEditableMail implements EditableMailInterface
{
    /** The survey the preview links to: it never exists */
    public const string SAMPLE_SURVEY_ID = '00000000-0000-4000-8000-000000000000';

    private const string SAMPLE_TOKEN = '0000000000000000000000000000000000000000000000000000000000000000';

    private const string DEFAULT_VARIANT = 'named_account';

    public function __construct(
        private SiteBrandingServiceInterface $branding,
        private TimezoneServiceInterface $timezone,
    ) {}

    /** Whether this is the reminder sent to whoever has not answered yet */
    abstract protected function isReminder(): bool;

    public function placeholders(): array
    {
        return [
            // Empty for anonymous surveys and for addresses without an account
            new MailPlaceholderDTO('name', __('surveys::emails.editable.placeholders.name'), mayBeEmpty: true),
            new MailPlaceholderDTO('site', __('surveys::emails.editable.placeholders.site')),
            new MailPlaceholderDTO('title', __('surveys::emails.editable.placeholders.title')),
            // Empty for surveys that stay open until someone closes them
            new MailPlaceholderDTO('closes_at', __('surveys::emails.editable.placeholders.closes_at'), mayBeEmpty: true),
        ];
    }

    public function slots(): EditableMailSlotsDTO
    {
        return new EditableMailSlotsDTO(subject: true, body: true, signOff: true, mainButton: false, extraButtons: true);
    }

    public function defaultSubject(): string
    {
        return __('surveys::emails.'.$this->mailKey().'.subject', ['title' => '{{title}}', 'site' => '{{site}}']);
    }

    public function defaultBody(): string
    {
        return '';
    }

    public function defaultSignOff(): string
    {
        return '';
    }

    public function defaultMainButton(): ?MailButton
    {
        return null;
    }

    public function variants(): array
    {
        return [
            'named_account' => __('surveys::emails.editable.variants.named_account'),
            'named_address' => __('surveys::emails.editable.variants.named_address'),
            'anonymous_account' => __('surveys::emails.editable.variants.anonymous_account'),
            'anonymous_address' => __('surveys::emails.editable.variants.anonymous_address'),
        ];
    }

    public function preview(?MailContentDocument $document, ?string $variant): MailMessage
    {
        $variant = $variant !== null && array_key_exists($variant, $this->variants()) ? $variant : self::DEFAULT_VARIANT;
        $toAddress = str_ends_with($variant, '_address');

        $notification = SurveyInvitation::preview(
            surveyTitle: __('surveys::emails.editable.sample_title'),
            url: $toAddress
                ? route('surveys.guest', [self::SAMPLE_SURVEY_ID, self::SAMPLE_TOKEN])
                : route('surveys.respond', self::SAMPLE_SURVEY_ID),
            // A week from today at 20:00 on the site's clock, whatever the storage zone
            closesAt: $this->timezone->format($this->timezone->today()->modify('+7 days')->setTime(20, 0)),
            anonymous: str_starts_with($variant, 'anonymous_'),
            reminder: $this->isReminder(),
            siteName: $this->branding->siteName(),
            document: $document,
        );

        $notifiable = $toAddress
            ? (new AnonymousNotifiable)->route('mail', 'ejemplo@example.test')
            : (new UserModel)->forceFill(['name' => __('surveys::emails.editable.sample_name')]);

        return $notification->toMail($notifiable);
    }

    private function mailKey(): string
    {
        return $this->isReminder() ? 'reminder' : 'invitation';
    }
}
