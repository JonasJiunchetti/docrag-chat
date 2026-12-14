<?php

namespace App\Services;

use App\Contracts\AnswerGenerator;
use App\Contracts\Embedder;
use App\DataTransferObjects\Passage;
use App\DataTransferObjects\SmokeCheckResult;
use App\Exceptions\AiProviderMisconfigured;
use App\Exceptions\AiProviderUnavailable;
use App\Exceptions\DocumentProcessingFailed;
use App\Exceptions\SmokeAssertionFailed;
use App\Services\Chat\CitationParser;
use App\Services\Chat\PromptBuilder;
use Throwable;

/**
 * One cheap, real call per provider shape the app relies on (specs/features/009, foundations §10.1):
 * 2 embedding requests and 1 streamed answer. It sends only the fixed, non-confidential text below,
 * never anything from the database or the document store.
 */
class ProviderSmokeCheck
{
    public const SENTENCE = 'The refund window is 30 days.';

    public const QUESTION = 'What is the refund window?';

    public function __construct(private readonly Embedder $embedder, private readonly AnswerGenerator $generator, private readonly PromptBuilder $prompts, private readonly CitationParser $citations) {}

    /**
     * @return list<SmokeCheckResult> one per check, in order; a failing check never stops the others
     */
    public function run(): array
    {
        $dimensions = (int) config('documents.embedding_dimensions');

        $results = [
            $this->check('embedDocuments', function () use ($dimensions): string {
                $vectors = $this->embedder->embedDocuments([self::SENTENCE]);
                if (count($vectors) !== 1) {
                    throw new SmokeAssertionFailed('expected 1 vector, got '.count($vectors));
                }

                return $this->describeVector($vectors[0], $dimensions);
            }),
            $this->check('embedQuery', fn (): string => $this->describeVector($this->embedder->embedQuery(self::QUESTION), $dimensions)),
        ];

        $passages = [new Passage(0, 'Smoke test', null, 0, self::SENTENCE, 1.0)];
        $answer = '';

        $results[] = $this->check('stream answer', function () use ($passages, &$answer): string {
            $prompt = $this->prompts->build(self::QUESTION, $passages, []);
            $stream = $this->generator->stream($prompt);

            $deltas = 0;
            foreach ($stream as $delta) {
                $answer .= $delta;
                $deltas++;
            }
            $tokens = $stream->getReturn();

            if (trim($answer) === '') {
                throw new SmokeAssertionFailed('the answer is empty');
            }
            if ($deltas < 2 && $tokens === null) {
                throw new SmokeAssertionFailed('the answer came as a single delta with no token count');
            }

            return "{$deltas} delta(s), ".($tokens === null ? 'no token count' : "{$tokens} tokens");
        });

        $results[] = $this->check('citation', function () use ($passages, &$answer): string {
            $parsed = $this->citations->parse($answer, $passages);
            if ($parsed->citations === []) {
                throw new SmokeAssertionFailed('the answer has no valid [n] citation');
            }

            return count($parsed->citations).' citation(s) found';
        });

        return $results;
    }

    /**
     * @param  callable(): string  $check  returns the detail on success, throws on failure
     */
    private function check(string $name, callable $check): SmokeCheckResult
    {
        try {
            return new SmokeCheckResult($name, true, $check());
        } catch (SmokeAssertionFailed|AiProviderUnavailable|AiProviderMisconfigured|DocumentProcessingFailed $e) {
            return new SmokeCheckResult($name, false, $e->getMessage());
        } catch (Throwable $e) {
            // Unknown failures are reported by class only: their message could carry a request detail.
            return new SmokeCheckResult($name, false, 'unexpected error ('.$e::class.')');
        }
    }

    /**
     * @param  list<mixed>  $vector
     */
    private function describeVector(array $vector, int $dimensions): string
    {
        if (count($vector) !== $dimensions) {
            throw new SmokeAssertionFailed("expected {$dimensions} dimensions, got ".count($vector));
        }
        foreach ($vector as $value) {
            if (! is_float($value) && ! is_int($value)) {
                throw new SmokeAssertionFailed('the vector holds a non-numeric value');
            }
        }

        return "vector of {$dimensions} dimensions";
    }
}
