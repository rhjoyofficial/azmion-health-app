<?php

declare(strict_types=1);

namespace Tests\Architecture\Support;

use BackedEnum;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Queue as QueueAttribute;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * Every place in our source that names a queue, with the name. A name must be a plain string, a string constant or a
 * case of a string enum; anything else (a variable, a setting, an expression) is reported with `queue` null, so the
 * rule that uses this fails instead of passing over it.
 *
 * It reads: onQueue() and allOnQueue() on anything, pushOn(), laterOn(), queueOn(), job($job, $queue) of the schedule,
 * the queue argument of the Queue and Mail facades, #[Queue], and in a queued class its $queue or $broadcastQueue and
 * what viaQueue(), viaQueues() and broadcastQueue() return.
 */
final class QueueScan
{
    /** Method (lower case) => position of its queue argument, on any object or class. */
    private const array METHODS = ['onqueue' => 0, 'allonqueue' => 0, 'pushon' => 0, 'lateron' => 0, 'queueon' => 0, 'job' => 1];

    /** The same for facade methods whose names are too common to read on every object. */
    private const array FACADES = [
        Queue::class => ['push' => 2, 'later' => 3, 'bulk' => 2],
        Mail::class => ['queue' => 1, 'later' => 2],
        Schedule::class => [],
    ];

    /** Queue facade calls that send work elsewhere in a way this scan does not follow: always reported. */
    private const array UNFOLLOWED = ['route', 'forward', 'connection', 'pushraw'];

    private const array PROPERTIES = ['queue', 'broadcastQueue'];

    private const array NAMING_METHODS = ['viaqueue', 'viaqueues', 'broadcastqueue'];

    /**
     * @param  list<string>  $files  absolute paths
     * @return list<array{file: string, line: int, queue: ?string}> in the order of the source; queue null = unreadable
     */
    public static function names(array $files): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $found = [];
        foreach ($files as $file) {
            $resolver = new NodeTraverser(new NameResolver);
            $tree = $resolver->traverse($parser->parse((string) file_get_contents($file)) ?? []);
            $inFile = [];
            foreach (self::expressions($tree) as [$line, $value]) {
                $queue = $value === null ? null : self::read($value);
                // `false` is a written null: the place names no queue, the job goes to the connection's own.
                if ($queue !== false) {
                    $inFile[] = ['file' => $file, 'line' => $line, 'queue' => $queue];
                }
            }
            usort($inFile, fn (array $a, array $b): int => $a['line'] <=> $b['line']);
            $found = [...$found, ...$inFile];
        }

        return $found;
    }

    /**
     * @param  array<Node>  $tree
     * @return list<array{0: int, 1: ?Expr}> the line and the expression that gives the name; null = cannot be read
     */
    private static function expressions(array $tree): array
    {
        $find = new NodeFinder;
        $found = [];

        foreach ($find->find($tree, fn (Node $node): bool => $node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall) as $call) {
            /** @var Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call */
            if (! $call->name instanceof Node\Identifier) {
                continue;
            }
            $method = $call->name->toLowerString();
            $class = $call instanceof Expr\StaticCall && $call->class instanceof Node\Name ? $call->class->toString() : '';
            $line = $call->name->getStartLine();
            if ($class === Queue::class && in_array($method, self::UNFOLLOWED, true)) {
                $found[] = [$line, null];

                continue;
            }
            $position = self::METHODS[$method] ?? self::FACADES[$class][$method] ?? null;
            if ($position !== null) {
                $argument = self::argument($call->args, $position);
                // Only the calls whose queue comes first must have one; for the others it is optional.
                if ($argument !== false || $position === 0) {
                    $found[] = [$line, $argument === false ? null : $argument];
                }
            }
        }

        foreach ($find->findInstanceOf($tree, Node\Attribute::class) as $attribute) {
            if ($attribute->name->toString() === QueueAttribute::class) {
                $argument = self::argument($attribute->args, 0);
                $found[] = [$attribute->getStartLine(), $argument === false ? null : $argument];
            }
        }

        foreach ($find->findInstanceOf($tree, Stmt\ClassLike::class) as $class) {
            if (self::isQueued($class)) {
                $found = [...$found, ...self::insideQueued($class)];
            }
        }

        // `$job->queue = ...` from outside; `$this->queue = ...` belongs to its class above.
        foreach (self::assignments($tree) as $assign) {
            /** @var Expr\PropertyFetch $target */
            $target = $assign->var;
            if (! ($target->var instanceof Expr\Variable && $target->var->name === 'this')) {
                $found[] = [$assign->getStartLine(), $assign->expr];
            }
        }

        return $found;
    }

    /** @return list<array{0: int, 1: ?Expr}> */
    private static function insideQueued(Stmt\ClassLike $class): array
    {
        $find = new NodeFinder;
        $found = [];
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                // No default names nothing yet: the assignment that fills it is read below.
                if (in_array($item->name->toString(), self::PROPERTIES, true) && $item->default !== null) {
                    $found[] = [$item->getStartLine(), $item->default];
                }
            }
        }
        foreach ($class->getMethods() as $method) {
            foreach ($method->params as $parameter) {
                // A promoted $queue is chosen by whoever builds the job: not readable here.
                if ($parameter->flags !== 0 && $parameter->var instanceof Expr\Variable && in_array($parameter->var->name, self::PROPERTIES, true)) {
                    $found[] = [$parameter->getStartLine(), null];
                }
            }
            if (in_array($method->name->toLowerString(), self::NAMING_METHODS, true)) {
                foreach ($find->findInstanceOf($method->stmts ?? [], Stmt\Return_::class) as $return) {
                    // viaQueues() returns one name per channel.
                    $values = $return->expr instanceof Expr\Array_
                        ? array_map(fn (Node\ArrayItem $item): ?Expr => $item->unpack ? null : $item->value, $return->expr->items)
                        : [$return->expr];
                    foreach ($values as $value) {
                        $found[] = [($value ?? $return)->getStartLine(), $value];
                    }
                }
            }
        }
        foreach (self::assignments([$class]) as $assign) {
            /** @var Expr\PropertyFetch $target */
            $target = $assign->var;
            if ($target->var instanceof Expr\Variable && $target->var->name === 'this') {
                $found[] = [$assign->getStartLine(), $assign->expr];
            }
        }

        return $found;
    }

    /**
     * @param  array<Node>  $tree
     * @return list<Expr\Assign|Expr\AssignOp> every write to a property called queue or broadcastQueue
     */
    private static function assignments(array $tree): array
    {
        /** @var list<Expr\Assign|Expr\AssignOp> */
        return array_values((new NodeFinder)->find($tree, fn (Node $node): bool => ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp)
            && $node->var instanceof Expr\PropertyFetch
            && $node->var->name instanceof Node\Identifier
            && in_array($node->var->name->toString(), self::PROPERTIES, true)));
    }

    /**
     * A class whose $queue the framework reads. `queue` is also an everyday word here (the instant GP queue), so other
     * classes may use it. A class that cannot be loaded counts as queued: loud, never skipped.
     */
    private static function isQueued(Stmt\ClassLike $class): bool
    {
        $name = $class->namespacedName?->toString();
        if ($name === null || ! (class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name))) {
            return true;
        }

        return is_subclass_of($name, ShouldQueue::class) || is_subclass_of($name, ShouldBroadcast::class)
            || method_exists($name, 'onQueue') || trait_exists($name);
    }

    /**
     * The argument at $position or named `queue`; false when the call has none; null when it cannot be told
     * (`...$arguments`, or the method taken as a callable).
     *
     * @param  array<Arg|Node\VariadicPlaceholder>  $arguments
     */
    private static function argument(array $arguments, int $position): Expr|false|null
    {
        foreach ($arguments as $argument) {
            if (! $argument instanceof Arg || $argument->unpack) {
                return null;
            }
            if ($argument->name?->toString() === 'queue') {
                return $argument->value;
            }
        }
        $argument = $arguments[$position] ?? null;

        return $argument instanceof Arg && $argument->name === null ? $argument->value : false;
    }

    /** The name, false for a written null, null when it is nothing this scan can read. */
    private static function read(Expr $value): string|false|null
    {
        if ($value instanceof Expr\ConstFetch && $value->name->toLowerString() === 'null') {
            return false;
        }
        // QueueName::Maintenance->value
        if ($value instanceof Expr\PropertyFetch && $value->name instanceof Node\Identifier && $value->name->toString() === 'value') {
            $value = $value->var;
        }
        if ($value instanceof Node\Scalar\String_) {
            return $value->value === '' ? null : $value->value;
        }
        if (! $value instanceof Expr\ClassConstFetch || ! $value->class instanceof Node\Name || ! $value->name instanceof Node\Identifier) {
            return null;
        }
        $constant = $value->class->toString().'::'.$value->name->toString();
        $read = defined($constant) ? constant($constant) : null;
        $read = $read instanceof BackedEnum ? $read->value : $read;

        return is_string($read) && $read !== '' ? $read : null;
    }
}
