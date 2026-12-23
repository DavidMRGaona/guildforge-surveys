<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Infrastructure;

use App\Application\AnnouncedContent\Contracts\AnnouncedContentSourceInterface;
use App\Application\AnnouncedContent\Enums\AnnouncedContentStatus;
use App\Domain\Surveys\Events\GeneralSurveyOpened;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\Event;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\AnnouncedContent\SurveyAnnouncedContentSource;
use Modules\Surveys\Infrastructure\Services\ChannelSurveyAnnouncer;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use Tests\Support\AnnouncedContent\AnnouncedContentSourceTestCase;

/**
 * A general survey announced on opening goes out only while it can still be answered (core#1169).
 */
final class SurveyAnnouncedContentSourceTest extends AnnouncedContentSourceTestCase
{
    protected ?string $moduleName = 'surveys';

    public function test_the_event_says_who_answers_for_the_survey(): void
    {
        Event::fake([GeneralSurveyOpened::class]);

        $id = $this->createAnnounceableContent();

        Event::assertDispatched(
            GeneralSurveyOpened::class,
            fn (GeneralSurveyOpened $event): bool => $event->surveyId === $id && $event->sourceType === $this->announcedContentSource()->type(),
        );
    }

    public function test_a_deleted_survey_no_longer_goes_out(): void
    {
        $id = $this->createAnnounceableContent();

        $url = $this->announcedContentUrl($id);

        $this->surveys()->delete(new SurveyId($id));

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($id, $url));
    }

    /** The command that closes it runs every few minutes: the date decides before it does */
    public function test_a_survey_past_its_closing_date_no_longer_goes_out(): void
    {
        $id = $this->createAnnounceableContent();

        $this->travel(8)->days();

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($id));
    }

    public function test_a_survey_sent_back_to_review_does_not_go_out(): void
    {
        $id = $this->createAnnounceableContent();
        $survey = $this->surveys()->findOrFail(new SurveyId($id));

        $survey->submitForReview((string) UserModel::factory()->create()->id, new DateTimeImmutable);
        $this->surveys()->save($survey);

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($id));
    }

    /** Still open, but the link that was announced refuses to answer */
    public function test_a_survey_whose_public_link_was_renewed_does_not_go_out_with_the_old_one(): void
    {
        $id = $this->openSurvey(announce: true, publicLink: true);
        $announced = $this->announcedContentUrl($id);
        $this->assertSame(AnnouncedContentStatus::Announceable, $this->announcedContentStatus($id, $announced));

        $survey = $this->surveys()->findOrFail(new SurveyId($id));
        $survey->renewPublicToken(str_repeat('b', 40));
        $this->surveys()->save($survey);

        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($id, $announced));
    }

    public function test_a_survey_nobody_asked_to_announce_does_not_go_out(): void
    {
        $this->assertSame(AnnouncedContentStatus::Withdrawn, $this->announcedContentStatus($this->openSurvey(announce: false)));
    }

    protected function announcedContentSource(): AnnouncedContentSourceInterface
    {
        return $this->app->make(SurveyAnnouncedContentSource::class);
    }

    protected function createAnnounceableContent(): string
    {
        return $this->openSurvey(announce: true);
    }

    protected function withdrawAnnounceableContent(string $id): void
    {
        $this->app->make(SurveyLifecycleService::class)->close(new SurveyId($id));
    }

    protected function announcedContentUrl(string $id): string
    {
        return ChannelSurveyAnnouncer::urlOf($this->surveys()->findOrFail(new SurveyId($id)));
    }

    private function openSurvey(bool $announce, bool $publicLink = false): string
    {
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: 'Horario del local',
            description: null,
            definition: SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: AudienceType::AllUsers,
            publicLinkEnabled: $publicLink,
            closesAt: new DateTimeImmutable('+7 days'),
        );
        $survey->chooseChannelAnnouncement($announce);
        $this->surveys()->save($survey);
        $this->app->make(SurveyLifecycleService::class)->open($survey->id());

        return $survey->id()->value;
    }

    private function surveys(): SurveyRepositoryInterface
    {
        return $this->app->make(SurveyRepositoryInterface::class);
    }
}
