<?php

declare(strict_types=1);

namespace Modules\Surveys\Application\Contracts;

use Modules\Surveys\Application\DTOs\StoredAnswerFile;
use Modules\Surveys\Application\Enums\VoterNames;
use Modules\Surveys\Domain\ValueObjects\Submission\AnswerValue;
use Modules\Surveys\Domain\ValueObjects\SurveyId;

/**
 * Aggregates over a survey's stored answers. Each method takes the questions it should look at.
 */
interface SurveyResultsQueryInterface
{
    public function responseCount(SurveyId $surveyId): int;

    /**
     * Responses that came with a participation (an account, a guest or a verified address): the
     * only ones that count towards the minimum of an anonymous survey.
     */
    public function verifiedResponseCount(SurveyId $surveyId): int;

    /**
     * @param  list<string>  $questionIds
     * @return array<string, int> question id => responses that answered it
     */
    public function answeredCounts(SurveyId $surveyId, array $questionIds): array;

    /**
     * @param  list<string>  $questionIds
     * @return array<string, int> question id => verified responses that answered it
     */
    public function verifiedAnsweredCounts(SurveyId $surveyId, array $questionIds): array;

    /**
     * @param  list<string>  $questionIds
     * @return array<string, array<string, int>> question id => option id (Submission::OTHER for "Other") => answers
     */
    public function optionCounts(SurveyId $surveyId, array $questionIds): array;

    /**
     * @param  list<string>  $questionIds
     * @return array<string, array<string, array<string, int>>> question id => row id => column id => answers
     */
    public function cellCounts(SurveyId $surveyId, array $questionIds): array;

    /**
     * How often each place of a ranking went to each option.
     *
     * @param  list<string>  $questionIds
     * @return array<string, array<string, array<int, int>>> question id => option id => place => answers
     */
    public function positionCounts(SurveyId $surveyId, array $questionIds): array;

    /**
     * @param  list<string>  $questionIds
     * @return array<string, array<int, int>> question id => value => answers
     */
    public function numberCounts(SurveyId $surveyId, array $questionIds): array;

    /**
     * @param  list<string>  $questionIds
     * @return array<string, array<string, int>> question id => text value => answers
     */
    public function textCounts(SurveyId $surveyId, array $questionIds): array;

    /**
     * Free text, and the text of "Other" on choice questions, ordered by the answer's random id
     * so the list keeps no trace of who answered when.
     *
     * @param  list<string>  $questionIds
     * @return array<string, list<string>>
     */
    public function texts(SurveyId $surveyId, array $questionIds): array;

    /**
     * Who chose each option, by name: the account's current one, public or not as asked, or the
     * guest's. Only meaningful on named surveys, where responses keep the person. An account without
     * a public name is still counted, under a text that says so.
     *
     * @param  list<string>  $questionIds
     * @return array<string, array<string, list<string>>> question id => option id => names, sorted
     */
    public function voters(SurveyId $surveyId, array $questionIds, VoterNames $names): array;

    /**
     * Who chose each column of each row (a grid, or the answer to each slot of an availability
     * question), by name, as voters() does for options.
     *
     * @param  list<string>  $questionIds
     * @return array<string, array<string, array<string, list<string>>>> question id => row id => column id => names, sorted
     */
    public function cellVoters(SurveyId $surveyId, array $questionIds, VoterNames $names): array;

    /**
     * Every response with its values for the given questions (none when it left them all
     * unanswered): what SectionNavigator needs to know the sections each response reached, and
     * what a quiz is scored from. The name (the account's current one or the guest's) is only
     * there on named surveys, and only for whoever organizes or manages them: never the public name.
     *
     * @param  list<string>  $questionIds
     * @return list<array{verified: bool, name: ?string, values: list<AnswerValue>}>
     */
    public function responseValues(SurveyId $surveyId, array $questionIds): array;

    /**
     * The files sent to the given questions, by their random id so the list keeps no trace of
     * who sent which.
     *
     * @param  list<string>  $questionIds
     * @return array<string, list<StoredAnswerFile>> question id => files
     */
    public function answerFiles(SurveyId $surveyId, array $questionIds): array;

    /**
     * Texts and files taken away with the data of whoever sent them (personal data, surveys#183):
     * their answers still count.
     *
     * @param  list<string>  $questionIds
     * @return array<string, int> question id => texts or files
     */
    public function removedCounts(SurveyId $surveyId, array $questionIds): array;

    public function answerFile(string $fileId): ?StoredAnswerFile;
}
