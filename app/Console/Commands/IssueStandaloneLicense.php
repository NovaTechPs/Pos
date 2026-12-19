<?php

namespace App\Console\Commands;

use App\Services\StandaloneLicense;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('standalone:issue-license {machine_code : The machine code shown on the store\'s activation page} {--months=12 : Months from today} {--until= : Last day the subscription works (YYYY-MM-DD), instead of --months}')]
#[Description('Issue an activation code for a standalone desktop store (needs STANDALONE_LICENSE_PRIVATE_KEY).')]
class IssueStandaloneLicense extends Command
{
    public function handle(): int
    {
        try {
            $machineCode = StandaloneLicense::normalizeMachineCode((string) $this->argument('machine_code'));
            $until = $this->option('until');
            $expiresOn = $until !== null
                ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $until)
                : CarbonImmutable::today()->addMonthsNoOverflow(max(1, (int) $this->option('months')));
            if ($expiresOn === false || $expiresOn->lt(CarbonImmutable::today())) {
                throw new RuntimeException('The last day must be a date from today on, as YYYY-MM-DD.');
            }
            $code = StandaloneLicense::issue($machineCode, $expiresOn);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Activation code for {$machineCode}, valid until {$expiresOn->format('Y-m-d')}:");
        $this->line($code);

        return self::SUCCESS;
    }
}
