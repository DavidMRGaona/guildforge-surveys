<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature\Filament;

use App\Application\Linking\DTOs\LinkableRecordDTO;
use App\Application\Linking\Services\LinkableRecordSourceRegistryInterface;
use App\Application\Surveys\Enums\SurveySubjectStatus;
use App\Application\Surveys\Services\SurveySubjectSourceRegistryInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Surveys\Filament\Support\SubjectCopyTargets;
use Modules\Surveys\Tests\Support\ExampleThingLinkableSource;
use Modules\Surveys\Tests\Support\ExampleThingSource;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The subjects «Duplicar» offers a subject survey's copy: those of its type the person finds
 * among the linkable records, that the surveys source still knows and that were not cancelled,
 * named with their date so monthly subjects with the same title can be told apart.
 */
final class SubjectCopyTargetsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    private SubjectCopyTargets $targets;

    private string $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
        ExampleThingSource::reset();
        ExampleThingLinkableSource::reset();
        $this->app->make(SurveySubjectSourceRegistryInterface::class)->register(ExampleThingSource::class);
        $this->app->make(LinkableRecordSourceRegistryInterface::class)->register(ExampleThingLinkableSource::class, 'surveys');
        $this->targets = $this->app->make(SubjectCopyTargets::class);
        $this->userId = UserModel::factory()->create()->id;
    }

    protected function tearDown(): void
    {
        ExampleThingSource::reset();
        ExampleThingLinkableSource::reset();

        parent::tearDown();
    }

    public function test_it_offers_the_subjects_found_with_their_date(): void
    {
        $this->assertSame([
            'thing-1' => 'Partida de ejemplo · 05/01/2030',
            'thing-3' => 'Otra partida de ejemplo · 05/02/2030',
        ], $this->targets->search(ExampleThingSource::TYPE, '', $this->userId));
    }

    public function test_it_searches_by_title(): void
    {
        $this->assertSame(
            ['thing-3' => 'Otra partida de ejemplo · 05/02/2030'],
            $this->targets->search(ExampleThingSource::TYPE, 'otra', $this->userId),
        );
    }

    public function test_cancelled_subjects_and_those_the_surveys_source_does_not_know_are_left_out(): void
    {
        ExampleThingSource::$otherStatus = SurveySubjectStatus::Cancelled;
        ExampleThingLinkableSource::$records[] = new LinkableRecordDTO(ExampleThingSource::TYPE, 'thing-9', 'Partida sin encuestas');

        $this->assertSame(['thing-1' => 'Partida de ejemplo · 05/01/2030'], $this->targets->search(ExampleThingSource::TYPE, '', $this->userId));
        $this->assertFalse($this->targets->offers(ExampleThingSource::TYPE, 'thing-3', $this->userId));
        $this->assertFalse($this->targets->offers(ExampleThingSource::TYPE, 'thing-9', $this->userId));
    }

    public function test_a_subject_is_offered_only_while_the_person_finds_it(): void
    {
        $this->assertTrue($this->targets->offers(ExampleThingSource::TYPE, 'thing-3', $this->userId));

        ExampleThingLinkableSource::$records = [];

        $this->assertFalse($this->targets->offers(ExampleThingSource::TYPE, 'thing-3', $this->userId));
        $this->assertSame([], $this->targets->search(ExampleThingSource::TYPE, '', $this->userId));
    }

    public function test_a_type_without_linkable_records_offers_nothing(): void
    {
        $this->app->make(LinkableRecordSourceRegistryInterface::class)->clear();

        $this->assertFalse($this->targets->isAvailable(ExampleThingSource::TYPE));
        $this->assertSame([], $this->targets->search(ExampleThingSource::TYPE, '', $this->userId));
    }

    public function test_the_label_names_any_subject_the_surveys_source_knows(): void
    {
        $this->assertSame('Otra partida de ejemplo · 05/02/2030', $this->targets->label(ExampleThingSource::TYPE, 'thing-3'));
        $this->assertNull($this->targets->label(ExampleThingSource::TYPE, 'thing-9'));
    }
}
