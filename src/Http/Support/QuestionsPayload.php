<?php

declare(strict_types=1);

namespace Modules\Surveys\Http\Support;

use Modules\Surveys\Application\Services\AvailabilitySlotFormatter;
use Modules\Surveys\Domain\Enums\QuestionType;
use Modules\Surveys\Domain\ValueObjects\Definition\Option;
use Modules\Surveys\Domain\ValueObjects\Definition\Question;
use Modules\Surveys\Domain\ValueObjects\Definition\ScaleSettings;
use Modules\Surveys\Domain\ValueObjects\Definition\SurveyDefinition;

/**
 * What a survey asked, for its organizer to read while the results are still hidden: built from
 * the definition alone, so no answer, count or anything that follows from them can travel here.
 * Quiz keys and jumps are left out too: the questions and their options are all it shows.
 */
final readonly class QuestionsPayload
{
    public function __construct(private AvailabilitySlotFormatter $slots) {}

    /**
     * @return list<array{id: string, title: string, help: ?string, type: string, required: bool, options: list<string>, allowOther: bool, rows: list<string>, columns: list<string>, scale: ?array{min: int, max: int, minLabel: ?string, maxLabel: ?string}, stars: ?int}>
     */
    public function of(SurveyDefinition $definition): array
    {
        return array_map(fn (Question $question): array => [
            'id' => $question->id,
            'title' => $question->title,
            'help' => $question->help,
            'type' => $question->type->value,
            'required' => $question->required,
            'options' => $this->options($question),
            'allowOther' => $question->type->allowsOther() && $question->allowOther,
            'rows' => $this->labels($question->type === QuestionType::Grid ? $question->grid->rows ?? [] : []),
            'columns' => $this->labels($question->type === QuestionType::Grid ? $question->grid->columns ?? [] : []),
            'scale' => $question->type === QuestionType::LinearScale && $question->scale instanceof ScaleSettings ? [
                'min' => $question->scale->min,
                'max' => $question->scale->max,
                'minLabel' => $question->scale->minLabel,
                'maxLabel' => $question->scale->maxLabel,
            ] : null,
            'stars' => $question->type === QuestionType::StarRating ? $question->stars ?? 5 : null,
        ], $definition->questions());
    }

    /**
     * The options to pick or put in order, or the dates an availability question proposes.
     *
     * @return list<string>
     */
    private function options(Question $question): array
    {
        if ($question->type === QuestionType::Availability) {
            return array_map($this->slots->label(...), $question->slots);
        }

        return $question->type->hasOptions() ? $this->labels($question->options) : [];
    }

    /**
     * @param  list<Option>  $options
     * @return list<string>
     */
    private function labels(array $options): array
    {
        return array_map(static fn (Option $option): string => $option->label, $options);
    }
}
