<?php

namespace Tests\PHPStan;

use Docrag\PHPStan\Rules\NoQueriesOutsideRepositoriesRule;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<NoQueriesOutsideRepositoriesRule>
 */
class NoQueriesOutsideRepositoriesRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoQueriesOutsideRepositoriesRule(self::getContainer()->getByType(ReflectionProvider::class), ['App\Repositories', 'App\Models']);
    }

    public function test_it_reports_queries_in_a_controller(): void
    {
        $suffix = ' outside a repository. Only classes in App\Repositories query the database.';

        $this->analyse([__DIR__.'/Fixtures/ControllerQueries.php'], [
            ['Static call App\Models\User::query() on an Eloquent model'.$suffix, 12],
            ['Static call App\Models\Document::find() on an Eloquent model'.$suffix, 13],
            ['Static call App\Models\User::create() on an Eloquent model'.$suffix, 14],
            ['Call to save() on an Eloquent model'.$suffix, 19],
            ['Call to delete() on an Eloquent model'.$suffix, 20],
            ['Call to load() on an Eloquent model'.$suffix, 21],
            ['Call to Illuminate\Database\Eloquent\Relations\Relation::get()'.$suffix, 22],
        ]);
    }

    public function test_it_allows_queries_inside_a_repository(): void
    {
        $this->analyse([__DIR__.'/Fixtures/RepositoryQueries.php'], []);
    }
}
