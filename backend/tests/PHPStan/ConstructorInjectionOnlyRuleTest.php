<?php

namespace Tests\PHPStan;

use Docrag\PHPStan\Rules\ConstructorInjectionOnlyRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<ConstructorInjectionOnlyRule>
 */
class ConstructorInjectionOnlyRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ConstructorInjectionOnlyRule(['App\Services', 'App\Repositories', 'App\Http\Controllers'], ['App\Services', 'App\Repositories']);
    }

    public function test_it_reports_collaborators_received_as_method_arguments(): void
    {
        $class = 'App\Services\Fixtures\InjectionViolations';
        $message = fn (string $method, string $type, string $parameter) => sprintf('Method %s::%s() receives %s through the parameter $%s. Inject it through the constructor.', $class, $method, $type, $parameter);

        $this->analyse([__DIR__.'/Fixtures/InjectionViolations.php'], [
            [$message('repositoryAsArgument', 'App\Repositories\DocumentRepository', 'documents'), 13],
            [$message('serviceAsArgument', 'App\Services\UserService', 'users'), 15],
            [$message('unionOfCollaborators', 'App\Repositories\DocumentRepository', 'either'), 17],
            [$message('unionOfCollaborators', 'App\Services\UserService', 'either'), 17],
            [$message('privateMethodIsCheckedToo', 'App\Services\UserService', 'users'), 19],
        ]);
    }

    public function test_it_allows_constructor_injection_and_http_inputs(): void
    {
        $this->analyse([__DIR__.'/Fixtures/InjectionAllowed.php'], []);
    }

    public function test_it_ignores_classes_outside_the_checked_namespaces(): void
    {
        $this->analyse([__DIR__.'/Fixtures/InjectionOutsideCheckedNamespaces.php'], []);
    }
}
