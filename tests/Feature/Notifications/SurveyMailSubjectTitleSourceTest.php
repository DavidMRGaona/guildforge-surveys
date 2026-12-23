<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Notifications;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Surveys\Infrastructure\Mail\SurveyMailSubjectTitleSource;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyModel;
use Modules\Surveys\Tests\Support\BuildsActivityResponses;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Mail\MailSubjectTitleSourceTestCase;

/**
 * What a muted survey is called now (core#1229): the contract's checks, and who reads it.
 */
final class SurveyMailSubjectTitleSourceTest extends MailSubjectTitleSourceTestCase
{
    use BuildsActivityResponses;
    use CreatesUsersWithPermissions;

    protected ?string $moduleName = 'surveys';

    protected function setUp(): void
    {
        parent::setUp();

        ExampleThingSource::reset();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    protected function mailSubjectTitleSource(): MailSubjectTitleSourceInterface
    {
        return $this->app->make(SurveyMailSubjectTitleSource::class);
    }

    protected function createTitledSubject(UserModel $account): string
    {
        $survey = $this->activitySurvey();
        $this->invite($survey, $account);

        return $survey->id;
    }

    protected function createTitledSubjectHiddenFrom(UserModel $account): string
    {
        return $this->createTitledSubject(UserModel::factory()->create());
    }

    protected function changeSubjectTitle(string $id): string
    {
        SurveyModel::query()->findOrFail($id)->update(['title' => 'Cena de verano']);

        return 'Cena de verano';
    }

    #[TestWith(['open'])]
    #[TestWith(['closed'])]
    public function test_whoever_it_was_sent_to_reads_it_and_answering_it_gives_nothing_away(string $status): void
    {
        $survey = $this->activitySurvey(['title' => 'Cena', 'status' => $status, 'anonymous' => true]);
        $this->invite($survey, $asked = UserModel::factory()->create());
        $this->participation($survey, $answered = UserModel::factory()->create());

        $this->assertSame('Cena', $this->mailSubjectTitleFor($asked, $survey->id));
        $this->assertNull($this->mailSubjectTitleFor($answered, $survey->id));
        $this->assertNull($this->mailSubjectTitleFor(UserModel::factory()->create(), $survey->id));
    }

    public function test_whoever_created_it_or_sent_it_for_review_reads_it_before_it_opens(): void
    {
        $creator = UserModel::factory()->create();
        $sender = UserModel::factory()->create();
        $survey = $this->activitySurvey(['title' => 'Cena', 'status' => 'draft', 'created_by' => $creator->id, 'submitted_by' => $sender->id]);

        $this->assertSame('Cena', $this->mailSubjectTitleFor($creator, $survey->id));
        $this->assertSame('Cena', $this->mailSubjectTitleFor($sender, $survey->id));
    }

    /** Asked live, as the subject's page does: one who no longer manages it does not read it */
    public function test_whoever_manages_its_subject_now_reads_it(): void
    {
        $manager = UserModel::factory()->create();
        $survey = $this->activitySurvey(['title' => 'Cena', 'status' => 'draft', 'subject_type' => ExampleThingSource::TYPE, 'subject_id' => 'thing-1']);

        ExampleThingSource::$managers = [$manager->id];
        $this->assertSame('Cena', $this->mailSubjectTitleFor($manager, $survey->id));

        ExampleThingSource::$managers = [];
        $this->assertNull($this->mailSubjectTitleFor($manager, $survey->id));
    }

    #[TestWith(['manage'])]
    #[TestWith(['view_results'])]
    #[TestWith(['moderate'])]
    public function test_whoever_sees_the_surveys_in_the_panel_reads_any(string $action): void
    {
        $survey = $this->activitySurvey(['title' => 'Cena', 'status' => 'draft']);

        $this->assertSame('Cena', $this->mailSubjectTitleFor($this->editorWithPermissions(['surveys:surveys.'.$action]), $survey->id));
    }
}
