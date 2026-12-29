<?php

declare(strict_types=1);

namespace Tests\Architecture\Support;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Every class our source hands to the queue: `Job::dispatch()` and its sisters, `new Job` written inside a call that dispatches,
 * and `Job::anything()` when that method of the job dispatches the job itself. A job that only dispatches itself is not started
 * by anybody, so it does not count. A job kept in a variable first is not followed: it is missing here, and the rule says so.
 */
final class JobStartScan
{
    /** `Job::dispatch()` (lower case). */
    private const array OWN = ['dispatch', 'dispatchif', 'dispatchunless', 'dispatchsync', 'dispatchafterresponse', 'withchain'];

    /** Calls that take the job as `new Job`: dispatch(), Bus::chain(), Queue::push() and the like. */
    private const array HANDS = ['dispatch', 'dispatch_sync', 'dispatchsync', 'dispatchnow', 'dispatchtoqueue', 'dispatchafterresponse',
        'chain', 'batch', 'withchain', 'push', 'pushon', 'later', 'lateron', 'bulk'];

    /**
     * @param  list<string>  $files  absolute paths
     * @return list<string> class names, sorted
     */
    public static function started(array $files): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $find = new NodeFinder;
        $started = [];
        $doors = [];
        $calls = [];
        foreach ($files as $file) {
            $tree = (new NodeTraverser(new NameResolver))->traverse($parser->parse((string) file_get_contents($file)) ?? []);
            foreach (self::places($tree) as [$inside, $method, $nodes]) {
                foreach ($find->find($nodes, fn (Node $node): bool => $node instanceof Expr\CallLike) as $call) {
                    /** @var Expr\CallLike $call */
                    foreach (self::handed($call, $inside, $find) as $job) {
                        if ($job === $inside) {
                            $doors["{$job}::{$method}"] = $job;
                        } else {
                            $started[$job] = true;
                        }
                    }
                    if ($call instanceof Expr\StaticCall && $call->class instanceof Node\Name && $call->name instanceof Node\Identifier) {
                        $class = self::name($call->class, $inside);
                        if ($class !== $inside) {
                            $calls[] = $class.'::'.$call->name->toLowerString();
                        }
                    }
                }
            }
        }
        foreach (array_intersect_key($doors, array_flip($calls)) as $job) {
            $started[$job] = true;
        }
        $names = array_keys($started);
        sort($names);

        return $names;
    }

    /**
     * The source cut into the methods of its classes and the code that stands in no class.
     *
     * @param  array<Node>  $tree
     * @return list<array{0: string, 1: string, 2: array<Node>}> class, method (lower case), statements
     */
    private static function places(array $tree): array
    {
        $places = [];
        $loose = [];
        foreach ($tree as $node) {
            $inner = $node instanceof Stmt\Namespace_ ? $node->stmts : [$node];
            foreach ($inner as $statement) {
                if (! $statement instanceof Stmt\ClassLike) {
                    $loose[] = $statement;

                    continue;
                }
                foreach ($statement->getMethods() as $method) {
                    $places[] = [(string) $statement->namespacedName, $method->name->toLowerString(), $method->stmts ?? []];
                }
            }
        }
        $places[] = ['', '', $loose];

        return $places;
    }

    /** @return list<string> the classes this one call puts on the queue */
    private static function handed(Expr\CallLike $call, string $inside, NodeFinder $find): array
    {
        $name = match (true) {
            $call instanceof Expr\FuncCall && $call->name instanceof Node\Name => strtolower($call->name->getLast()),
            ($call instanceof Expr\StaticCall || $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall)
                && $call->name instanceof Node\Identifier => $call->name->toLowerString(),
            default => '',
        };
        $jobs = [];
        if ($call instanceof Expr\StaticCall && $call->class instanceof Node\Name && in_array($name, self::OWN, true)) {
            $jobs[] = self::name($call->class, $inside);
        }
        if (in_array($name, self::HANDS, true)) {
            foreach ($find->findInstanceOf($call->getRawArgs(), Expr\New_::class) as $new) {
                if ($new->class instanceof Node\Name) {
                    $jobs[] = self::name($new->class, $inside);
                }
            }
        }

        return $jobs;
    }

    private static function name(Node\Name $class, string $inside): string
    {
        return in_array($class->toLowerString(), ['self', 'static'], true) ? $inside : $class->toString();
    }
}
