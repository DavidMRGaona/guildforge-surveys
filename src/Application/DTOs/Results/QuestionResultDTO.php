<?php

declare(strict_types=1);

namespace Modules\Surveys\Application\DTOs\Results;

use Modules\Surveys\Application\DTOs\StoredAnswerFile;
use Modules\Surveys\Domain\Enums\ChartType;
use Modules\Surveys\Domain\Enums\QuestionType;

final readonly class QuestionResultDTO
{
    /**
     * @param  int  $answered  responses that answered this question
     * @param  bool  $belowMinimum  an anonymous question too few people answered: nothing else is filled in
     * @param  list<ResultBucketDTO>  $buckets
     * @param  list<string>  $texts  free text, or the text of "Other"
     * @param  ?int  $reached  responses whose way through the sections reached this question, only
     *                         when that is fewer than all of them and, on an anonymous survey, at
     *                         least the minimum
     * @param  ?QuizQuestionResultDTO  $quiz  a scored question of a quiz, never for respondents
     * @param  list<StoredAnswerFile>  $files  the files sent to a file question, never for respondents
     * @param  int  $removed  texts or files that went with the data of whoever sent them, never for respondents
     */
    public function __construct(
        public string $questionId,
        public string $title,
        public QuestionType $type,
        public ChartType $chartType,
        public bool $hidden,
        public int $answered,
        public array $buckets = [],
        public ?GridResultDTO $grid = null,
        public ?float $mean = null,
        public ?float $median = null,
        public array $texts = [],
        public bool $belowMinimum = false,
        public ?int $reached = null,
        public ?RankingResultDTO $ranking = null,
        public ?AvailabilityResultDTO $availability = null,
        public ?QuizQuestionResultDTO $quiz = null,
        public array $files = [],
        public int $removed = 0,
    ) {}
}
