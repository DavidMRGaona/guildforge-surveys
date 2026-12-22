<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Support;

use App\Application\Surveys\DTOs\SurveyAudienceDTO;
use App\Application\Surveys\DTOs\SurveyGuestDTO;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Surveys\Application\DTOs\IncomingFile;
use Modules\Surveys\Application\DTOs\OpenedSurveyDTO;
use Modules\Surveys\Application\DTOs\Respondent;
use Modules\Surveys\Application\Factories\SubjectSnapshotFactory;
use Modules\Surveys\Application\Services\SubmissionService;
use Modules\Surveys\Application\Services\SurveyLifecycleService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AudienceType;
use Modules\Surveys\Domain\Enums\PublicLinkMode;
use Modules\Surveys\Domain\Enums\SurveyKind;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\ResultsSettings;
use Modules\Surveys\Domain\ValueObjects\SurveyId;

/**
 * Surveys opened and answered as the module does it, for what it keeps of people: a choice with
 * «Other» (q-day), free text (q-text), a date (q-date) and a file (q-file).
 */
trait BuildsPersonalData
{
    /**
     * @param  list<UserModel>  $accounts
     * @param  list<SurveyGuestDTO>  $guests
     * @return array{SurveyId, OpenedSurveyDTO}
     */
    private function openTo(array $accounts, array $guests, bool $anonymous = false, bool $verifiedLink = false, ?DateTimeImmutable $closesAt = null, bool $neverCloses = false): array
    {
        ExampleThingSource::reset();
        ExampleThingSource::$audience = new SurveyAudienceDTO(array_map(static fn (UserModel $user): string => $user->id, $accounts), $guests);
        $question = static fn (string $id, string $type, string $title, array $more = []): array => ['id' => $id, 'type' => $type, 'title' => $title, 'required' => false, ...$more];
        $survey = new Survey(
            id: SurveyId::generate(),
            kind: SurveyKind::Form,
            title: 'Valora la partida',
            description: null,
            definition: SurveyDefinition::fromArray(['sections' => [['id' => 's-1', 'questions' => [
                $question('q-day', 'single_choice', '¿Qué día?', ['allow_other' => true, 'options' => [['id' => 'o-1', 'label' => 'Viernes'], ['id' => 'o-2', 'label' => 'Sábado']]]),
                $question('q-text', 'paragraph', '¿Qué te ha parecido?'),
                $question('q-date', 'date', '¿Cuándo jugaste?'),
                $question('q-file', 'file', 'Una foto', ['file' => ['accept' => ['image'], 'max_mb' => 5]]),
            ]]]]),
            anonymous: $anonymous,
            results: ResultsSettings::defaultsFor(SurveyKind::Form),
            audienceType: AudienceType::Subject,
            publicLinkEnabled: $verifiedLink,
            subject: SubjectSnapshotFactory::fromDto((new ExampleThingSource)->find('thing-1') ?? throw new LogicException('The example thing exists.')),
            closesAt: $neverCloses ? null : ($closesAt ?? now()->addDays(7)->toDateTimeImmutable()),
            publicLinkMode: PublicLinkMode::VerifiedEmail,
        );
        $this->app->make(SurveyRepositoryInterface::class)->save($survey);

        return [$survey->id(), $this->app->make(SurveyLifecycleService::class)->open($survey->id(), notify: false)];
    }

    /**
     * @param  array<string, mixed>  $answers
     */
    private function respond(SurveyId $id, Respondent $respondent, array $answers = [], ?IncomingFile $file = null): void
    {
        $this->app->make(SubmissionService::class)->submit($id, $respondent, $answers, $file instanceof IncomingFile ? [$file] : []);
    }

    private function closeSurvey(SurveyId $id): void
    {
        $this->app->make(SurveyLifecycleService::class)->close($id);
    }

    /**
     * Every row of every table of the module, as stored.
     *
     * @return array<string, string>
     */
    private function everyRow(): array
    {
        $rows = [];
        foreach (DB::connection()->getSchemaBuilder()->getTables() as $table) {
            if (str_starts_with((string) $table['name'], 'surveys_')) {
                $rows[$table['name']] = DB::table($table['name'])->orderBy('id')->get()->toJson();
            }
        }
        ksort($rows);

        return $rows;
    }
}
