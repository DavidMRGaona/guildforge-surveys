<?php

declare(strict_types=1);

namespace Modules\Surveys\Tests\Feature;

use Modules\Surveys\SurveysServiceProvider;
use Tests\Support\Modules\ModuleTestCase;

final class ModuleBootsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'surveys';

    protected bool $autoEnableModule = true;

    public function test_module_is_enabled_and_its_provider_is_loaded(): void
    {
        $module = $this->findModule('surveys');

        $this->assertNotNull($module);
        $this->assertTrue($module->isEnabled());
        $this->assertNotNull($this->app->getProvider(SurveysServiceProvider::class));
    }

    public function test_manifest_requires_the_core_with_the_privacy_policy_pieces(): void
    {
        /** @var array{requires: array{core: string}, storesUtc: bool} $manifest */
        $manifest = json_decode((string) file_get_contents(__DIR__.'/../../module.json'), true, flags: JSON_THROW_ON_ERROR);

        // The title of a workbook is escaped (openspout 4.33.1) from 3.132.0, after period totals for reports (core#1333, 3.131.0), the texts of the modules in the privacy policy (core#1278, 3.128.0), the guard against formulas in exported files (core#1302, 3.127.0), the announced content contract (core#1169, 3.121.0), personal data sources and retention periods (core#1055, core#1056, 3.117.0), editable mails (3.110.0), usage events (3.105.0), users.bot_key (3.94.0) and the activity contract (3.86.0)
        $this->assertSame('^3.132.0', $manifest['requires']['core']);
        $this->assertTrue($manifest['storesUtc']);
    }
}
