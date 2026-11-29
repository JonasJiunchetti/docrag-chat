<?php

declare(strict_types=1);

namespace Docrag\PHPStan\Rules;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Only repositories run database queries. The Pest arch tests can forbid the DB facade and the
 * Builder classes, but an arch test cannot tell `User::query()` from a route-bound `User $user`
 * type-hint. This rule looks at the calls themselves.
 *
 * Reported, in any class outside the allowed namespaces:
 *  - any static call on an Eloquent model (User::query(), User::find(), User::create() ...);
 *  - a persisting or loading method called on a model instance (save, update, delete, load ...);
 *  - any method called on an Eloquent builder, query builder or relation.
 *
 * Limit: a type PHPStan cannot narrow to a model (for example `$request->user()`, typed as an
 * Authenticatable) is not detected.
 *
 * @implements Rule<CallLike>
 */
final class NoQueriesOutsideRepositoriesRule implements Rule
{
    private const MODEL_INSTANCE_QUERY_METHODS = [
        'save', 'savequietly', 'saveorfail', 'update', 'updatequietly', 'updateorfail',
        'delete', 'deletequietly', 'forcedelete', 'restore', 'push', 'touch',
        'load', 'loadmissing', 'loadcount', 'loadmax', 'loadmin', 'loadsum', 'loadavg', 'loadexists',
        'refresh', 'fresh', 'increment', 'decrement',
    ];

    /**
     * @param  list<string>  $allowedNamespaces  namespaces that may query (repositories, and the models themselves)
     */
    public function __construct(private readonly ReflectionProvider $reflectionProvider, private readonly array $allowedNamespaces) {}

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof MethodCall && ! $node instanceof StaticCall) {
            return [];
        }

        if (! $node->name instanceof Identifier || $this->isAllowed($scope->getNamespace())) {
            return [];
        }

        $method = $node->name->toString();

        if ($node instanceof StaticCall) {
            return $this->checkStaticCall($node, $method, $scope);
        }

        return $this->checkMethodCall($node, $method, $scope);
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function checkStaticCall(StaticCall $node, string $method, Scope $scope): array
    {
        if (! $node->class instanceof Name) {
            return [];
        }

        $className = $scope->resolveName($node->class);
        if (! $this->reflectionProvider->hasClass($className)) {
            return [];
        }

        $class = $this->reflectionProvider->getClass($className);
        if ($class->getName() !== Model::class && ! $class->isSubclassOf(Model::class)) {
            return [];
        }

        // Inside a model's own subclass hierarchy a call on self/static/parent is the model's business,
        // but those live in App\Models, which is allowed above.
        return [$this->error(sprintf('Static call %s::%s() on an Eloquent model', $className, $method))];
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function checkMethodCall(MethodCall $node, string $method, Scope $scope): array
    {
        $type = $scope->getType($node->var);

        foreach ([EloquentBuilder::class, QueryBuilder::class, Relation::class] as $builderClass) {
            if ((new ObjectType($builderClass))->isSuperTypeOf($type)->yes()) {
                return [$this->error(sprintf('Call to %s::%s()', $builderClass, $method))];
            }
        }

        if (
            in_array(strtolower($method), self::MODEL_INSTANCE_QUERY_METHODS, true)
            && (new ObjectType(Model::class))->isSuperTypeOf($type)->yes()
        ) {
            return [$this->error(sprintf('Call to %s() on an Eloquent model', $method))];
        }

        return [];
    }

    private function error(string $what): IdentifierRuleError
    {
        return RuleErrorBuilder::message($what.' outside a repository. Only classes in App\Repositories query the database.')
            ->identifier('docrag.noQueriesOutsideRepositories')
            ->build();
    }

    private function isAllowed(?string $namespace): bool
    {
        if ($namespace === null) {
            return true;
        }

        foreach ($this->allowedNamespaces as $allowed) {
            if ($namespace === $allowed || str_starts_with($namespace, $allowed.'\\')) {
                return true;
            }
        }

        // Only the application namespace is policed; vendor-like or root-namespace code is not ours.
        return ! str_starts_with($namespace, 'App\\') && $namespace !== 'App';
    }
}
