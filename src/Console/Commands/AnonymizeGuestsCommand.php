<?php

declare(strict_types=1);

namespace Modules\Surveys\Console\Commands;

use Illuminate\Console\Command;
use Modules\Surveys\Infrastructure\PersonalData\GuestAnonymizer;

final class AnonymizeGuestsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'surveys:anonymize-guests';

    /**
     * @var string
     */
    protected $description = 'Anonymize the guests of surveys that ended longer ago than the site\'s retention period';

    public function handle(GuestAnonymizer $anonymizer): int
    {
        $this->info("Anonymized {$anonymizer->run()} guest(s).");

        return self::SUCCESS;
    }
}
