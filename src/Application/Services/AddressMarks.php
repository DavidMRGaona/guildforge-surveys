<?php

declare(strict_types=1);

namespace Modules\Surveys\Application\Services;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Modules\Surveys\Domain\Services\EmailNormalizer;
use Modules\Surveys\Domain\ValueObjects\SurveyId;

/**
 * What stands for an address without keeping it: keyed hashes, per survey. A plain hash could be
 * reversed by guessing addresses, and the same address leaves nothing to match across surveys.
 */
final class AddressMarks
{
    /** Tells the module's references from the ones a subject's source gives its guests. */
    public const string REFERENCE_PREFIX = 'email:';

    /**
     * Keeps an address to one answer on the verified public link, while the survey is open. A
     * "+tag" makes no new person.
     */
    public static function reference(SurveyId $id, #[\SensitiveParameter] string $email): string
    {
        return self::REFERENCE_PREFIX.self::hash($id->value.'|'.EmailNormalizer::normalize($email));
    }

    /**
     * Finds what a closed survey keeps of a guest when they ask for it. It compares addresses as
     * the personal data contract does: with its "+tag", an address is somebody else's.
     */
    public static function fingerprint(string $surveyId, #[\SensitiveParameter] string $email): string
    {
        return self::hash("personal-data|{$surveyId}|".PersonalDataSubject::normaliseEmail($email));
    }

    private static function hash(#[\SensitiveParameter] string $value): string
    {
        $key = config('app.key');

        return hash_hmac('sha256', $value, is_string($key) ? $key : '');
    }
}
