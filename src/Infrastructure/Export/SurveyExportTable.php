<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\Export;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Surveys\Application\Contracts\SurveyResultsQueryInterface;
use Modules\Surveys\Application\Contracts\SurveySettingsInterface;
use Modules\Surveys\Application\DTOs\StoredAnswerFile;
use Modules\Surveys\Application\Services\AvailabilitySlotFormatter;
use Modules\Surveys\Application\Services\ResultsService;
use Modules\Surveys\Domain\Entities\Survey;
use Modules\Surveys\Domain\Enums\AvailabilityAnswer;
use Modules\Surveys\Domain\Enums\QuestionType;
use Modules\Surveys\Domain\Exceptions\ResultsNotAvailableException;
use Modules\Surveys\Domain\Repositories\SurveyRepositoryInterface;
use Modules\Surveys\Domain\Services\QuizScorer;
use Modules\Surveys\Domain\Services\SectionNavigator;
use Modules\Surveys\Domain\ValueObjects\Definition\GridSettings;
use Modules\Surveys\Domain\ValueObjects\Definition\Option;
use Modules\Surveys\Domain\ValueObjects\Definition\Question;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Domain\ValueObjects\Submission\AnswerValue;
use Modules\Surveys\Domain\ValueObjects\Submission\Submission;
use Modules\Surveys\Domain\ValueObjects\SurveyId;
use Modules\Surveys\Infrastructure\Files\AnswerFileLinks;

/**
 * A survey's responses as a table: one row per response, ordered by its random id, and one
 * column per question (a grid has one per row, an availability question one per slot). Date and person only on named surveys: on an
 * anonymous one the day could single out whoever answered it. Anonymous surveys follow the rules
 * of the results page, the minimum per question included. A quiz ends each row with its score,
 * left out while a scored question is withheld (the score would give its answer away).
 */
final readonly class SurveyExportTable
{
    private const int BATCH = 200;

    public function __construct(
        private SurveyRepositoryInterface $surveys,
        private SurveyResultsQueryInterface $query,
        private ResultsService $results,
        private SurveySettingsInterface $settings,
        private TimezoneServiceInterface $timezone,
        private AvailabilitySlotFormatter $slots,
    ) {}

    /**
     * @throws ResultsNotAvailableException while an anonymous survey cannot show its results
     */
    public function build(SurveyId $id, ?DateTimeImmutable $now = null): ExportTable
    {
        $survey = $this->surveys->findOrFail($id);
        $reason = $this->results->panelHiddenReason($survey, $this->query->verifiedResponseCount($id), $now ?? now()->toDateTimeImmutable());

        if ($reason !== null) {
            throw ResultsNotAvailableException::for($id->value, $reason);
        }

        /** @var list<array{Question, ?Option}> $columns */
        $columns = [];
        $headers = $survey->isAnonymous() ? [] : [__('surveys::messages.export.date'), __('surveys::messages.export.person')];

        foreach ($survey->definition()->questions() as $question) {
            // A column per grid row, per option of a ranking with its place, and per proposed slot
            $parts = match ($question->type) {
                QuestionType::Grid => $question->grid->rows ?? [],
                QuestionType::Ranking => $question->options,
                QuestionType::Availability => array_map(fn ($slot): Option => new Option($slot->id, $this->slots->label($slot)), $question->slots),
                default => [],
            };
            if ($parts !== []) {
                foreach ($parts as $part) {
                    $columns[] = [$question, $part];
                    $headers[] = "{$question->title}: {$part->label}";
                }

                continue;
            }

            $columns[] = [$question, null];
            $headers[] = $question->title;
        }

        $withheld = $this->withheldQuestions($survey);
        $scorer = new QuizScorer;
        $scored = array_map(static fn (Question $question): string => $question->id, $scorer->scoredQuestions($survey->definition()));
        $withScore = $scored !== [] && array_intersect($scored, $withheld) === [];
        if ($withScore) {
            $headers[] = __('surveys::messages.export.score', ['max' => $scorer->maxPoints($survey->definition())]);
        }

        return new ExportTable(
            array_map(static fn (mixed $header): string => is_string($header) ? $header : '', $headers),
            $this->rows($survey, $columns, $withheld, $withScore, $this->files($survey)),
            Str::slug($survey->title()).'-'.$this->timezone->today()->format('Y-m-d'),
            $survey->title(),
        );
    }

    /**
     * @param  list<array{Question, ?Option}>  $columns
     * @param  list<string>  $withheld
     * @param  array<string, StoredAnswerFile>  $files  file id => file
     * @return Generator<int, list<string|int|null>>
     */
    private function rows(Survey $survey, array $columns, array $withheld, bool $withScore, array $files): Generator
    {
        $named = ! $survey->isAnonymous();
        // "Not reached" would give away, row by row, a withheld answer that decided the way
        $marksReach = $survey->definition()->hasBranching()
            && array_intersect($survey->definition()->branchingQuestionIds(), $withheld) === [];

        $responses = DB::table('surveys_responses as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.survey_id', $survey->id()->value)
            ->orderBy('r.id')
            ->select(['r.id', 'r.submitted_on', 'u.name as user_name', 'r.guest_name'])
            ->lazy(self::BATCH);

        $batch = [];
        foreach ($responses as $response) {
            $batch[] = $response;

            if (count($batch) === self::BATCH) {
                yield from $this->batch($batch, $columns, $named, $withheld, $marksReach ? $survey->definition() : null, $withScore ? $survey->definition() : null, $files);
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield from $this->batch($batch, $columns, $named, $withheld, $marksReach ? $survey->definition() : null, $withScore ? $survey->definition() : null, $files);
        }
    }

    /**
     * @param  list<object>  $responses
     * @param  list<array{Question, ?Option}>  $columns
     * @param  list<string>  $withheld
     * @param  ?SurveyDefinition  $definition  set when cells of questions a response did not reach say so
     * @param  ?SurveyDefinition  $quiz  set when each row ends with its score
     * @param  array<string, StoredAnswerFile>  $files  file id => file
     * @return Generator<int, list<string|int|null>>
     */
    private function batch(array $responses, array $columns, bool $named, array $withheld, ?SurveyDefinition $definition, ?SurveyDefinition $quiz, array $files): Generator
    {
        $notReached = __('surveys::messages.export.not_reached');
        $notReached = is_string($notReached) ? $notReached : '';
        $ids = array_map(static fn (object $response): string => self::string($response->id ?? null), $responses);
        $answers = [];
        foreach (DB::table('surveys_answers')->whereIn('response_id', $ids)->orderBy('id')->get() as $answer) {
            $answers[self::string($answer->response_id)][self::string($answer->question_id)][] = $answer;
        }

        foreach ($responses as $response) {
            $responseId = self::string($response->id ?? null);
            $row = [];
            // With jumps, a blank cell is a question left unanswered, never one the way skipped
            $reached = $definition instanceof SurveyDefinition ? $this->reached($definition, $answers[$responseId] ?? []) : null;

            if ($named) {
                $name = $response->user_name ?? $response->guest_name ?? null;
                $row[] = self::string($response->submitted_on ?? null);
                $row[] = is_string($name) ? $name : null;
            }

            foreach ($columns as [$question, $part]) {
                $row[] = match (true) {
                    in_array($question->id, $withheld, true) => null,
                    $reached !== null && ! in_array($question->id, $reached, true) => $notReached,
                    // A link to the file, signed and good for some days: never the file itself
                    $question->type === QuestionType::File => $this->fileLink($files, $answers[$responseId][$question->id] ?? []),
                    default => $this->value($question, $part, $answers[$responseId][$question->id] ?? []),
                };
            }

            if ($quiz instanceof SurveyDefinition) {
                $row[] = (new QuizScorer)->score($quiz, new Submission($this->answerValues($answers[$responseId] ?? [])))->points;
            }

            yield $row;
        }
    }

    /**
     * @param  ?Option  $part  the grid row, the ranked option or the slot of the column
     * @param  list<object>  $answers
     */
    private function value(Question $question, ?Option $part, array $answers): string|int|null
    {
        if ($answers === []) {
            return null;
        }

        if ($part instanceof Option && $question->type === QuestionType::Ranking) {
            foreach ($answers as $answer) {
                if (($answer->option_id ?? null) === $part->id && is_numeric($answer->number_value ?? null)) {
                    return (int) $answer->number_value;
                }
            }

            return null;
        }

        if ($part instanceof Option && $question->type === QuestionType::Availability) {
            foreach ($answers as $answer) {
                $answered = AvailabilityAnswer::tryFrom(self::string($answer->option_id ?? null));
                if (($answer->row_id ?? null) === $part->id && $answered instanceof AvailabilityAnswer) {
                    return self::string(__("surveys::messages.availability.answers.{$answered->value}"));
                }
            }

            return null;
        }

        if ($part instanceof Option && $question->grid instanceof GridSettings) {
            foreach ($answers as $answer) {
                if (($answer->row_id ?? null) === $part->id) {
                    return $this->label($question->grid->columns, self::string($answer->option_id ?? null));
                }
            }

            return null;
        }

        if ($question->type === QuestionType::LinearScale || $question->type === QuestionType::StarRating) {
            $number = $answers[0]->number_value ?? null;

            return is_numeric($number) ? (int) $number : null;
        }

        if ($question->type->isChoice()) {
            // In the order of the definition, "Other" last: never the random order of the answer ids
            $chosenIds = array_map(static fn (object $answer): ?string => is_string($answer->option_id ?? null) ? $answer->option_id : null, $answers);
            $labels = [];
            foreach ($question->options as $option) {
                if (in_array($option->id, $chosenIds, true)) {
                    $labels[] = $option->label;
                }
            }

            foreach ($answers as $answer) {
                if (($answer->option_id ?? null) === null) {
                    $text = self::string($answer->text_value ?? null);
                    $other = __('surveys::messages.export.other', ['text' => $text === '' ? __('surveys::messages.export.removed_other') : $text]);
                    $labels[] = is_string($other) ? $other : '';
                }
            }

            return implode('; ', $labels);
        }

        $text = $answers[0]->text_value ?? null;

        // Gone with the data of whoever wrote it, unlike a question left unanswered
        return $text === '' ? self::string(__('surveys::messages.export.removed_text')) : (is_string($text) ? $text : null);
    }

    /**
     * Every file of the survey's file questions, by id.
     *
     * @return array<string, StoredAnswerFile>
     */
    private function files(Survey $survey): array
    {
        $questionIds = array_values(array_map(
            static fn (Question $question): string => $question->id,
            array_filter($survey->definition()->questions(), static fn (Question $question): bool => $question->type === QuestionType::File),
        ));

        $files = [];
        foreach ($this->query->answerFiles($survey->id(), $questionIds) as $questionFiles) {
            foreach ($questionFiles as $file) {
                $files[$file->id] = $file;
            }
        }

        return $files;
    }

    /**
     * @param  array<string, StoredAnswerFile>  $files
     * @param  list<object>  $answers
     */
    private function fileLink(array $files, array $answers): ?string
    {
        $file = $files[self::string($answers[0]->text_value ?? null)] ?? null;

        return match (true) {
            $file instanceof StoredAnswerFile => AnswerFileLinks::forExport($file),
            $answers !== [] => self::string(__('surveys::messages.export.removed_file')),
            default => null,
        };
    }

    /**
     * The questions a response reached, from its stored answers.
     *
     * @param  array<string, list<object>>  $answers  question id => answer rows
     * @return list<string>
     */
    private function reached(SurveyDefinition $definition, array $answers): array
    {
        return (new SectionNavigator)->reachedQuestionIds($definition, new Submission($this->answerValues($answers)));
    }

    /**
     * @param  array<string, list<object>>  $answers  question id => answer rows
     * @return list<AnswerValue>
     */
    private function answerValues(array $answers): array
    {
        $values = [];
        foreach ($answers as $questionId => $rows) {
            foreach ($rows as $answer) {
                $values[] = new AnswerValue(
                    (string) $questionId,
                    is_string($answer->option_id ?? null) ? $answer->option_id : null,
                    is_string($answer->row_id ?? null) ? $answer->row_id : null,
                    is_string($answer->text_value ?? null) ? $answer->text_value : null,
                    is_numeric($answer->number_value ?? null) ? (int) $answer->number_value : null,
                );
            }
        }

        return $values;
    }

    /**
     * Questions of an anonymous survey too few verified people answered: their column stays empty.
     *
     * @return list<string>
     */
    private function withheldQuestions(Survey $survey): array
    {
        $minimum = $survey->isAnonymous() ? $this->settings->minResponses() : 0;
        if ($minimum === 0) {
            return [];
        }

        $ids = array_map(static fn (Question $question): string => $question->id, $survey->definition()->questions());
        $answered = $this->query->verifiedAnsweredCounts($survey->id(), $ids);

        return array_values(array_filter($ids, static fn (string $id): bool => ($answered[$id] ?? 0) < $minimum));
    }

    /**
     * @param  list<Option>  $options
     */
    private function label(array $options, string $id): string
    {
        foreach ($options as $option) {
            if ($option->id === $id) {
                return $option->label;
            }
        }

        return $id;
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
