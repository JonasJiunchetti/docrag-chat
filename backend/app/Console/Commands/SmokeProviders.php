<?php

namespace App\Console\Commands;

use App\Services\ProviderSmokeCheck;
use Illuminate\Console\Command;

/**
 * Checks, with real calls, the provider shapes the app relies on (specs/features/009). Not a test:
 * Pest, the hooks and ci.yml never run it; the weekly smoke workflow and the owner do.
 */
class SmokeProviders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ai:smoke';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send one fixed sentence to the real embedding and answer providers and check the response shapes';

    public function __construct(private readonly ProviderSmokeCheck $smoke)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        if (config('ai.driver') === 'fake') {
            $this->error('ai:smoke needs the real providers, but AI_DRIVER is "fake". Set AI_DRIVER=real.');

            return self::FAILURE;
        }

        $failed = false;
        foreach ($this->smoke->run() as $result) {
            $this->line(sprintf('%s %s: %s', $result->passed ? 'PASS' : 'FAIL', $result->name, $result->detail));
            $failed = $failed || ! $result->passed;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
