<?php

declare(strict_types=1);

namespace Tests\Architecture\Support;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Every call of AuditLogger::audit() that hands over a reason, by name or as the fifth argument: `File::method`. */
final class AuditWordsScan
{
    /**
     * @param  list<string>  $files  absolute paths
     * @return list<string> sorted, each once
     */
    public static function withReason(array $files): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $find = new NodeFinder;
        $found = [];
        foreach ($files as $file) {
            foreach ($find->findInstanceOf($parser->parse((string) file_get_contents($file)) ?? [], ClassMethod::class) as $method) {
                $calls = $find->find([$method], static fn (Node $node): bool => $node instanceof Expr\MethodCall && $node->name instanceof Node\Identifier && $node->name->name === 'audit');
                foreach ($calls as $call) {
                    /** @var Expr\MethodCall $call */
                    if (array_any($call->args, static fn (Node\Arg|Node\VariadicPlaceholder $arg, int $i): bool => $arg instanceof Node\Arg && ($i >= 4 || $arg->unpack || $arg->name?->name === 'reason'))) {
                        $found[basename($file, '.php').'::'.$method->name->name] = true;
                    }
                }
            }
        }
        ksort($found);

        return array_keys($found);
    }
}
