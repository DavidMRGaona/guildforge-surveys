<?php

declare(strict_types=1);

namespace Modules\Surveys\Application\Contracts;

use DateTimeImmutable;
use Modules\Surveys\Application\DTOs\GuestRecipient;
use Modules\Surveys\Application\DTOs\StoredAnswerFile;
use Modules\Surveys\Domain\Exceptions\AlreadyAnsweredException;
use Modules\Surveys\Domain\ValueObjects\Submission\AnswerValue;
use Modules\Surveys\Domain\ValueObjects\SurveyId;

interface ResponseStoreInterface
{
    /**
     * Whether the survey went to this account, and the account is still somebody's: one that was
     * anonymized answers nothing more.
     */
    public function isRecipient(SurveyId $surveyId, string $userId): bool;

    /**
     * Whoever holds the single-use link whose token has this hash (a guest, or an address that
     * asked for it on the public link), or null when nobody on this survey has it.
     */
    public function guestRecipient(SurveyId $surveyId, string $tokenHash): ?GuestRecipient;

    /**
     * Whether this account or guest link has already answered: only participations are read.
     */
    public function hasParticipated(SurveyId $surveyId, ?string $userId, ?string $tokenHash): bool;

    /**
     * Stores the participation ("already answered") and the response with its values, all or
     * nothing. Nothing links one to the other on an anonymous survey.
     *
     * @param  string|null  $participantUserId  account that answered (null for guests and the public link)
     * @param  string|null  $participantTokenHash  guest link hash (null for accounts and the public link)
     * @param  DateTimeImmutable  $submittedOn  only its day is kept
     * @param  string|null  $responseUserId  only on named surveys
     * @param  string|null  $responseGuestName  only on named surveys
     * @param  list<AnswerValue>  $values
     * @param  list<StoredAnswerFile>  $files  the files the values point at
     * @param  string|null  $responseRecipientId  the guest's recipient, only on named surveys
     *
     * @throws AlreadyAnsweredException
     */
    public function record(
        SurveyId $surveyId,
        ?string $participantUserId,
        ?string $participantTokenHash,
        DateTimeImmutable $submittedOn,
        ?string $responseUserId,
        ?string $responseGuestName,
        array $values,
        array $files = [],
        ?string $responseRecipientId = null,
    ): void;
}
