<?php

declare(strict_types=1);

namespace Modules\Surveys\Infrastructure\PersonalData;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Illuminate\Support\Number;
use Modules\Surveys\Application\Services\AvailabilitySlotFormatter;
use Modules\Surveys\Domain\Enums\AvailabilityAnswer;
use Modules\Surveys\Domain\Enums\QuestionType;
use Modules\Surveys\Domain\ValueObjects\Definition\Option;
use Modules\Surveys\Domain\ValueObjects\Definition\Question;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerFileModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyAnswerModel;
use Modules\Surveys\Infrastructure\Persistence\Eloquent\Models\SurveyResponseModel;

/**
 * One response as its person reads it: each question answered, with the options by their label.
 */
final readonly class AnswersInWords
{
    public function __construct(
        private AvailabilitySlotFormatter $slots,
        private TimezoneServiceInterface $timezone,
    ) {}

    /**
     * @return list<array{question: string, values: non-empty-list<array<string, string|int>>}>
     */
    public function data(SurveyDefinition $definition, SurveyResponseModel $response): array
    {
        $rows = SurveyAnswerModel::query()->where('response_id', $response->id)->orderBy('id')->get()->groupBy('question_id');
        $files = SurveyAnswerFileModel::query()->where('response_id', $response->id)->get()->keyBy('id');
        $answers = [];

        foreach ($definition->questions() as $question) {
            $values = [];
            foreach ($this->inOrder($question, $rows->get($question->id)?->all() ?? []) as $row) {
                $value = $this->value($question, $row, $files->get((string) $row->text_value));
                if ($value !== []) {
                    $values[] = $value;
                }
            }

            if ($values !== []) {
                $answers[] = ['question' => $question->title, 'values' => $values];
            }
        }

        return $answers;
    }

    /**
     * The same answers as fields of the readable page: question => answer.
     *
     * @param  list<array{question: string, values: non-empty-list<array<string, string|int>>}>  $answers
     * @param  array<string, string>  $fields  the ones already there, whose labels are not repeated
     * @return array<string, string>
     */
    public function fields(array $answers, array $fields): array
    {
        foreach ($answers as $answer) {
            // Two questions may have the same title; a title may be a number alone
            $title = is_numeric($answer['question']) ? $answer['question'].'.' : $answer['question'];
            $label = $title;
            for ($copy = 2; isset($fields[$label]); $copy++) {
                $label = "{$title} ({$copy})";
            }

            $fields[$label] = implode('. ', array_map($this->words(...), $answer['values']));
        }

        return $fields;
    }

    /**
     * Rows have random ids: options, rows and places go as the survey shows them.
     *
     * @param  array<SurveyAnswerModel>  $rows
     * @return list<SurveyAnswerModel>
     */
    private function inOrder(Question $question, array $rows): array
    {
        $order = array_flip(array_map(static fn (object $part): string => $part->id, [...$question->options, ...$question->slots, ...($question->grid->rows ?? [])]));
        $place = static fn (SurveyAnswerModel $row): int => $question->type === QuestionType::Ranking
            ? (int) $row->number_value
            : $order[$row->row_id ?? $row->option_id ?? ''] ?? PHP_INT_MAX;
        usort($rows, static fn (SurveyAnswerModel $a, SurveyAnswerModel $b): int => $place($a) <=> $place($b));

        return $rows;
    }

    /**
     * @return array<string, string|int>
     */
    private function value(Question $question, SurveyAnswerModel $row, ?SurveyAnswerFileModel $file): array
    {
        return match ($question->type) {
            QuestionType::File => $file instanceof SurveyAnswerFileModel ? [
                'file' => $file->original_name ?? (string) __('surveys::personal_data.participation.unnamed_file'),
                'content_type' => $file->content_type,
                'size' => $file->size,
            ] : [],
            QuestionType::Grid => [
                'row' => $this->label($question->grid->rows ?? [], $row->row_id),
                'option' => $this->label($question->grid->columns ?? [], $row->option_id),
            ],
            QuestionType::Ranking => ['place' => (int) $row->number_value, 'option' => $this->label($question->options, $row->option_id)],
            QuestionType::Availability => $this->availability($question, $row),
            QuestionType::LinearScale, QuestionType::StarRating => ['number' => (int) $row->number_value],
            QuestionType::Date => ['date' => (string) $row->text_value],
            QuestionType::SingleChoice, QuestionType::MultipleChoice, QuestionType::Dropdown => $row->option_id !== null
                ? ['option' => $this->label($question->options, $row->option_id)]
                : $this->text('other', $row->text_value),
            QuestionType::ShortText, QuestionType::Paragraph, QuestionType::Time => $this->text('text', $row->text_value),
        };
    }

    /**
     * Nothing for a text erased before.
     *
     * @return array<string, string>
     */
    private function text(string $key, ?string $text): array
    {
        return $text === null || $text === '' ? [] : [$key => $text];
    }

    /**
     * @return array<string, string>
     */
    private function availability(Question $question, SurveyAnswerModel $row): array
    {
        $answer = AvailabilityAnswer::tryFrom((string) $row->option_id);
        foreach ($question->slots as $slot) {
            if ($slot->id === $row->row_id && $answer instanceof AvailabilityAnswer) {
                return ['row' => $this->slots->label($slot), 'option' => __("surveys::messages.availability.answers.{$answer->value}")];
            }
        }

        return [];
    }

    /**
     * @param  array<string, string|int>  $value
     */
    private function words(array $value): string
    {
        return match (true) {
            isset($value['file']) => __('surveys::personal_data.participation.file', ['name' => $value['file'], 'type' => $value['content_type'], 'size' => $this->size((int) $value['size'])]),
            isset($value['row']) => "{$value['row']}: {$value['option']}",
            isset($value['place']) => __('surveys::personal_data.participation.place', ['place' => $value['place'], 'option' => $value['option']]),
            isset($value['date']) => $this->day((string) $value['date']),
            isset($value['other']) => __('surveys::messages.export.other', ['text' => $value['other']]),
            default => (string) reset($value),
        };
    }

    /**
     * «1,5 MB» in Spanish, «1.5 MB» in English: on its own, Laravel writes every number as in English.
     */
    private function size(int $bytes): string
    {
        return Number::withLocale(app()->getLocale(), static fn (): string => Number::fileSize($bytes, maxPrecision: 1));
    }

    /**
     * A calendar day keeps its day, whatever the zone.
     */
    private function day(string $day): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $this->timezone->displayTimezone());

        return $date instanceof DateTimeImmutable ? $date->format('d/m/Y') : $day;
    }

    /**
     * @param  list<Option>  $options
     */
    private function label(array $options, ?string $id): string
    {
        foreach ($options as $option) {
            if ($option->id === $id) {
                return $option->label;
            }
        }

        return (string) $id;
    }
}
