<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Application;

use App\Application\QrCodes\Enums\QrCodeFormat;
use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Notification;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Application\Services\SurveyQrCodes;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Entities\SurveyTemplate;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\PublicLinkMode;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\Repositories\SurveyTemplateRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Domain\ValueObjects\SurveyTemplateId;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Modules\Surveys\Tests\Unit\Domain\ValueObjects\Definition\SurveyDefinitionTest;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The address a survey's QR code carries is the one already shared: the public link while there
 * is one, the signed-in address otherwise, and nothing while the survey takes no responses.
 */
final class SurveyQrCodesTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private SurveyRepositoryInterface $surveys;

    private SurveyLifecycleService $lifecycle;

    private SurveyQrCodes $codes;

    private UserModel $organizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        Notification::fake();
        ExampleThingSource::reset();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
        $this->organizer = UserModel::factory()->create();
        ExampleThingSource::$organizerIds = [$this->organizer->id];
        ExampleThingSource::$managers = [$this->organizer->id];
        ExampleThingSource::$audience = new SurveyAudienceDTO([UserModel::factory()->create()->id]);
        $this->travelTo(new DateTimeImmutable('2030-01-05T20:00:00+00:00'));

        $this->surveys = $this->app->make(SurveyRepositoryInterface::class);
        $this->lifecycle = $this->app->make(SurveyLifecycleService::class);
        $this->codes = $this->app->make(SurveyQrCodes::class);
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();

        parent::tearDown();
    }

    public function test_an_open_survey_with_a_public_link_shares_the_public_link(): void
    {
        $survey = $this->general(publicLink: true);
        $token = $this->lifecycle->open($survey->id(), notify: false)->publicToken;

        $this->assertIsString($token);
        $this->assertSame(route('surveys.public', [$survey->id()->value, $token]), $this->codes->shareUrl($survey->id()));
    }

    public function test_an_open_survey_without_a_public_link_shares_the_signed_in_address(): void
    {
        $survey = $this->general(publicLink: false);
        $this->lifecycle->open($survey->id(), notify: false);

        $this->assertSame(route('surveys.respond', $survey->id()->value), $this->codes->shareUrl($survey->id()));
    }

    public function test_a_renewed_public_link_moves_the_code_with_it(): void
    {
        $survey = $this->general(publicLink: true);
        $old = $this->lifecycle->open($survey->id(), notify: false)->publicToken;
        $this->lifecycle->renewPublicLink($survey->id());

        $url = $this->codes->shareUrl($survey->id());

        $this->assertIsString($old);
        $this->assertIsString($url);
        $this->assertStringNotContainsString($old, $url);
        $this->assertStringContainsString('/abierta/', $url);
    }

    public function test_no_address_while_the_survey_takes_no_responses(): void
    {
        $draft = $this->general(publicLink: true);
        $this->assertNull($this->codes->shareUrl($draft->id()));

        $closed = $this->general(publicLink: true);
        $this->lifecycle->open($closed->id(), notify: false);
        $this->lifecycle->close($closed->id());
        $this->assertNull($this->codes->shareUrl($closed->id()));

        // Past its closing date, before the scheduled close runs
        $late = $this->general(publicLink: false);
        $this->lifecycle->open($late->id(), notify: false);
        $this->assertNull($this->codes->shareUrl($late->id(), new DateTimeImmutable('2030-02-01T00:00:00+00:00')));

        $this->assertNull($this->codes->shareUrl(SurveyId::generate()));
    }

    public function test_the_organizer_gets_the_address_they_already_copy(): void
    {
        $survey = $this->subjectSurvey();
        $this->lifecycle->open($survey->id(), notify: false);

        $this->assertSame(route('surveys.respond', $survey->id()->value), $this->codes->organizerUrl($survey->id(), $this->organizer->id));
    }

    public function test_the_organizer_code_never_carries_the_public_link(): void
    {
        $survey = $this->subjectSurvey();
        $survey->changeAudience(AudienceType::Subject, [], true, false, PublicLinkMode::Open);
        $this->surveys->save($survey);
        $this->lifecycle->open($survey->id(), notify: false);

        $url = $this->codes->organizerUrl($survey->id(), $this->organizer->id);

        $this->assertSame(route('surveys.respond', $survey->id()->value), $url);
    }

    public function test_the_organizer_gets_nothing_while_the_survey_is_not_open(): void
    {
        $survey = $this->subjectSurvey();

        $this->assertNull($this->codes->organizerUrl($survey->id(), $this->organizer->id));
    }

    public function test_someone_who_does_not_manage_the_subject_is_refused(): void
    {
        $survey = $this->subjectSurvey();
        $this->lifecycle->open($survey->id(), notify: false);

        $this->expectException(AuthorizationException::class);

        $this->codes->organizerUrl($survey->id(), UserModel::factory()->create()->id);
    }

    public function test_an_unknown_survey_is_not_found_for_the_organizer(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $this->codes->organizerUrl(SurveyId::generate(), $this->organizer->id);
    }

    public function test_it_draws_the_address_as_svg_and_as_png(): void
    {
        $url = route('surveys.respond', SurveyId::generate()->value);

        $svg = $this->codes->render($url, QrCodeFormat::Svg);
        $png = $this->codes->render($url, QrCodeFormat::Png, 512);

        $this->assertStringContainsString('<svg', $svg->contents);
        $this->assertSame(QrCodeFormat::Png, $png->format);
        $this->assertStringStartsWith("\x89PNG", $png->contents);
        $this->assertSame([512, 512], array_slice((array) getimagesizefromstring($png->contents), 0, 2));
    }

    public function test_only_the_offered_png_sizes_are_drawn(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->codes->render(route('surveys.respond', SurveyId::generate()->value), QrCodeFormat::Png, 300);
    }

    private function general(bool $publicLink): Survey
    {
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: 'Encuesta de ejemplo',
            description: null,
            definition: SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
            anonymous: true,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: AudienceType::AllUsers,
            publicLinkEnabled: $publicLink,
            closesAt: new DateTimeImmutable('2030-01-12T20:00:00+00:00'),
            publicLinkMode: PublicLinkMode::Open,
        );
        $this->surveys->save($survey);

        return $survey;
    }

    private function subjectSurvey(): Survey
    {
        $template = new SurveyTemplate(
            SurveyTemplateId::generate(),
            'Valoración de ejemplo',
            null,
            SurveyKind::Form,
            SurveyDefinition::fromArray(SurveyDefinitionTest::everyTypeDefinition()),
        );
        $this->app->make(SurveyTemplateRepositoryInterface::class)->save($template);

        return $this->lifecycle->createFromTemplateForSubject(ExampleThingSource::TYPE, 'thing-1', $template, anonymous: true, durationDays: 7, subjectEndKey: null);
    }
}
