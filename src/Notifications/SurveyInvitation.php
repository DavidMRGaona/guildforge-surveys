<?php

declare(strict_types=1);

namespace Modules\Surveys\Notifications;

use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Application\Mail\Content\Services\EditableMailContentInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\Mail\Content\MailContentDocument;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use App\Notifications\Support\EditableMailMessage;
use App\Notifications\Support\EscapesMarkdown;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Notifications\EditableMails\SurveyInvitationEditableMail;
use Modules\Surveys\Notifications\EditableMails\SurveyReminderEditableMail;

/**
 * Invites someone to answer a survey, when it opens or as a reminder before it closes.
 * Accounts get the survey page; guests get their own single-use link. The queued job is
 * encrypted: a guest's link and address never sit in clear in the queue or failed jobs.
 *
 * The invitation and the reminder are two editable mails (surveys#174): wherever the association
 * changed nothing they say what they always said. The answer button and the lines with data stay.
 */
final class SurveyInvitation extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** The panel's preview: this unsaved content (null: the original text) instead of the stored one */
    private bool $previewing = false;

    private ?MailContentDocument $previewDocument = null;

    public function __construct(
        public readonly string $surveyTitle,
        public readonly string $url,
        public readonly ?string $closesAt,
        public readonly bool $anonymous,
        public readonly bool $reminder,
        public readonly string $siteName,
        public readonly ?string $surveyId = null,
    ) {}

    public static function preview(
        string $surveyTitle,
        string $url,
        ?string $closesAt,
        bool $anonymous,
        bool $reminder,
        string $siteName,
        ?MailContentDocument $document,
    ): self {
        $notification = new self($surveyTitle, $url, $closesAt, $anonymous, $reminder, $siteName);
        $notification->previewing = true;
        $notification->previewDocument = $document;

        return $notification;
    }

    public function mailCategory(): string
    {
        return SurveyMailCategories::INVITATIONS;
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    public function mailSubject(): ?MailSubjectDTO
    {
        return SurveyMailSubjects::survey($this->surveyId, $this->surveyTitle);
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        // Checked when it is delivered: still open, and the person is still in its audience and has not answered
        $path = $this->surveyId !== null
            && app(SubmissionService::class)->stateFor(SurveyId::fromString($this->surveyId), Respondent::account((string) ($notifiable instanceof Model ? $notifiable->getKey() : ''))) === SubmissionService::STATE_OPEN
            ? SiteNoticePath::of($this->url)
            : null;

        if ($path === null) {
            return null;
        }

        return new SiteNotificationDTO(
            title: __($this->reminder ? 'surveys::notices.reminder' : 'surveys::notices.invitation', ['title' => $this->surveyTitle]),
            url: $path,
            body: $this->closesAt === null ? null : (string) __('surveys::emails.closes_at', ['date' => $this->closesAt]),
            icon: 'vote',
        );
    }

    public function toMail(object $notifiable): MailMessage
    {
        $key = $this->reminder ? 'reminder' : 'invitation';
        $title = EscapesMarkdown::escape($this->surveyTitle);
        $content = $this->content([
            'name' => $this->recipientName($notifiable),
            'site' => $this->siteName,
            'title' => $this->surveyTitle,
            'closes_at' => $this->closesAt,
        ]);

        $mail = EditableMailMessage::subject(new MailMessage, $content, __("surveys::emails.{$key}.subject", ['title' => $this->surveyTitle, 'site' => $this->siteName]))
            ->greeting(__('surveys::emails.greeting'))
            ->line(__("surveys::emails.{$key}.intro", ['title' => $title, 'site' => EscapesMarkdown::escape($this->siteName)]))
            ->when($this->closesAt !== null, fn (MailMessage $mail): MailMessage => $mail->line(__('surveys::emails.closes_at', ['date' => $this->closesAt])))
            ->line(__($this->anonymous ? 'surveys::emails.anonymous' : 'surveys::emails.named'));
        // The mail has no general lines: the association's text only adds
        EditableMailMessage::body($mail, $content, static fn (MailMessage $mail): MailMessage => $mail);
        // Never editable: a guest's button carries their personal link
        $mail->action(__('surveys::emails.answer'), $this->url);
        EditableMailMessage::extraButtons($mail, $content);

        return EditableMailMessage::signOff($mail, $content, static fn (MailMessage $mail): MailMessage => $mail);
    }

    /**
     * The person's name only for a named survey sent to an account: an anonymous survey's mail
     * never names whom it is written to, and an address alone has no name.
     */
    private function recipientName(object $notifiable): ?string
    {
        return ! $this->anonymous && $notifiable instanceof UserModel ? $notifiable->name : null;
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function content(array $values): ResolvedMailContentDTO
    {
        $editable = app(EditableMailContentInterface::class);
        $key = $this->reminder ? SurveyReminderEditableMail::KEY : SurveyInvitationEditableMail::KEY;

        if (! $this->previewing) {
            return $editable->for($key, $values);
        }

        return $this->previewDocument instanceof MailContentDocument
            ? $editable->resolve($key, $this->previewDocument, $values)
            : ResolvedMailContentDTO::original();
    }
}
