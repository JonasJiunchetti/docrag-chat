<?php

namespace App\Console\Commands;

use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Services\PassageRetriever;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Development tool for tuning retrieval: prints what the chat would see for a question.
 */
class RetrievePassages extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'chat:retrieve {question : The question to search the library for}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Print the passages retrieved for a question, with document, page and score';

    public function __construct(private readonly PassageRetriever $retriever)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        try {
            $passages = $this->retriever->retrieve((string) $this->argument('question'));
        } catch (AiProviderUnavailable|AiProviderMisconfigured $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($passages === []) {
            $this->info('No passage is relevant enough.');

            return self::SUCCESS;
        }

        foreach ($passages as $i => $passage) {
            $this->line(sprintf('%d. %s, page %s, score %.3f: %s', $i + 1, $passage->documentName, $passage->page ?? '-', $passage->score, Str::limit(Str::squish($passage->content), 100)));
        }

        return self::SUCCESS;
    }
}
