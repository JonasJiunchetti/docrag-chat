<?php

declare(strict_types=1);

namespace Docrag\PHPStan\Rules;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\TypeCombinator;

/**
 * Collaborators (services and repositories) arrive through the constructor, never as
 * method arguments.
 *
 * A method other than __construct is reported when it lives in one of the checked
 * namespaces and one of its parameters is typed as a class from a collaborator namespace.
 * Everything else stays allowed on purpose: FormRequests, route-bound models, DTOs, enums
 * and framework types are inputs to the method, not injected collaborators.
 *
 * @implements Rule<InClassMethodNode>
 */
final class ConstructorInjectionOnlyRule implements Rule
{
    /**
     * @param  list<string>  $checkedNamespaces  where methods are inspected (e.g. App\Services)
     * @param  list<string>  $collaboratorNamespaces  classes that must only be injected through the constructor
     */
    public function __construct(private readonly array $checkedNamespaces, private readonly array $collaboratorNamespaces) {}

    public function getNodeType(): string
    {
        return InClassMethodNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $method = $node->getMethodReflection();
        if (strtolower($method->getName()) === '__construct') {
            return [];
        }

        $declaringClass = $method->getDeclaringClass()->getName();
        if (! $this->isInNamespaces($declaringClass, $this->checkedNamespaces)) {
            return [];
        }

        $errors = [];
        foreach ($method->getVariants() as $variant) {
            foreach ($variant->getParameters() as $parameter) {
                foreach (TypeCombinator::removeNull($parameter->getType())->getObjectClassNames() as $className) {
                    if (! $this->isInNamespaces($className, $this->collaboratorNamespaces)) {
                        continue;
                    }

                    $errors[] = RuleErrorBuilder::message(sprintf('Method %s::%s() receives %s through the parameter $%s. Inject it through the constructor.', $declaringClass, $method->getName(), $className, $parameter->getName()))
                        ->identifier('docrag.constructorInjectionOnly')
                        ->build();
                }
            }
        }

        return $errors;
    }

    /**
     * @param  list<string>  $namespaces
     */
    private function isInNamespaces(string $className, array $namespaces): bool
    {
        foreach ($namespaces as $namespace) {
            if (str_starts_with($className, rtrim($namespace, '\\').'\\')) {
                return true;
            }
        }

        return false;
    }
}
