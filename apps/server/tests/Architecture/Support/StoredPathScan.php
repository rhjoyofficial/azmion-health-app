<?php

declare(strict_types=1);

namespace Tests\Architecture\Support;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Who stores a file under which path of ObjectPath: `path by Class`, and whether the call hands over the person the file belongs to. */
final class StoredPathScan
{
    /** The calls of FileStore that keep a file, with the place of the argument for the person; storePdf() takes none. */
    private const array KEEPS = ['store' => 3, 'storeGenerated' => 4, 'storePdf' => null];

    /**
     * @param  list<string>  $files  absolute paths
     * @return array<string, 'person'|'nobody'|'not seen'> sorted by name; "not seen": the path goes somewhere else than straight into the store
     */
    public static function of(array $files): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $find = new NodeFinder;
        $found = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            if (! str_contains($source, 'ObjectPath::')) {
                continue;
            }
            $tree = $parser->parse($source) ?? [];
            $by = ' by '.basename($file, '.php');
            $seen = [];
            foreach ($find->findInstanceOf($tree, Expr\MethodCall::class) as $call) {
                $name = $call->name instanceof Node\Identifier ? $call->name->name : '';
                // Only the address is asked for, nothing is stored.
                if ($name === 'key' && self::isPath($call->var)) {
                    $seen[spl_object_id($call->var)] = true;
                }
                $first = $call->args[0] ?? null;
                if (! array_key_exists($name, self::KEEPS) || ! $first instanceof Arg || ! self::isPath($first->value)) {
                    continue;
                }
                $seen[spl_object_id($first->value)] = true;
                $what = $first->value->name->name.$by;
                $found[$what] = self::givesPerson($call->args, self::KEEPS[$name]) || ($found[$what] ?? null) === 'person' ? 'person' : 'nobody';
            }
            foreach ($find->find($tree, self::isPath(...)) as $path) {
                if (! isset($seen[spl_object_id($path)])) {
                    /** @var Expr\StaticCall $path */
                    $found[$path->name->name.$by] = 'not seen';
                }
            }
        }
        ksort($found);

        return $found;
    }

    /** @phpstan-assert-if-true Expr\StaticCall&object{name: Node\Identifier} $node */
    private static function isPath(Node $node): bool
    {
        return $node instanceof Expr\StaticCall && $node->name instanceof Node\Identifier && $node->class instanceof Node\Name && $node->class->getLast() === 'ObjectPath';
    }

    /** @param  array<Arg|Node\VariadicPlaceholder>  $args */
    private static function givesPerson(array $args, ?int $place): bool
    {
        return array_any($args, static fn (Arg|Node\VariadicPlaceholder $arg, int $i): bool => $arg instanceof Arg
            && ($arg->unpack || $arg->name?->name === 'ownerPersonId' || ($arg->name === null && $i === $place))
            && ! ($arg->value instanceof Expr\ConstFetch && $arg->value->name->toLowerString() === 'null'));
    }
}
