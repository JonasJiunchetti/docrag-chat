<?php

namespace Tests\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase as PHPStanRuleTestCase;

/**
 * PHPStan's test harness keeps its cache in sys_get_temp_dir().'/phpstan-tests' and creates
 * only that directory. On a fresh container the directory walker then reads a listings file
 * that does not exist yet, and the failed read surfaces as a test warning on the first run.
 * Preparing the cache directory and an empty listings file (which PHPStan treats as "no
 * listings" and later overwrites) makes every run start from the same state.
 *
 * @template TRule of Rule
 *
 * @extends PHPStanRuleTestCase<TRule>
 */
abstract class RuleTestCase extends PHPStanRuleTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $cacheDirectory = sys_get_temp_dir().'/phpstan-tests/cache';
        $listingsFile = $cacheDirectory.'/directory-listings.bin';

        if (! is_dir($cacheDirectory) && ! mkdir($cacheDirectory, 0777, true) && ! is_dir($cacheDirectory)) {
            throw new \RuntimeException("Could not create the PHPStan test cache directory {$cacheDirectory}.");
        }

        if (! file_exists($listingsFile) && file_put_contents($listingsFile, '') === false) {
            throw new \RuntimeException("Could not create the PHPStan test listings file {$listingsFile}.");
        }
    }
}
