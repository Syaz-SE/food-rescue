<?php

namespace App\Console\Commands;

use App\Services\TermsService;
use Illuminate\Console\Command;

class PublishTermsVersion extends Command
{
    protected $signature = 'terms:publish
        {version : Version identifier (e.g. 2.0)}
        {--require-acceptance : Require existing users to re-accept before using protected features}
        {--summary= : Optional summary of policy changes}';

    protected $description = 'Publish a new Terms and Conditions version and notify users on older versions.';

    public function handle(TermsService $termsService): int
    {
        $version = trim((string) $this->argument('version'));
        $requiresAcceptance = (bool) $this->option('require-acceptance');
        $summary = $this->option('summary');

        $result = $termsService->publishNewVersion(
            version: $version,
            requiresAcceptance: $requiresAcceptance,
            summary: $summary ?: null,
        );

        $this->info("Published Terms & Conditions version {$result['version']->version}.");
        $this->info("Notified {$result['notified_count']} user(s) on older versions.");

        return self::SUCCESS;
    }
}
