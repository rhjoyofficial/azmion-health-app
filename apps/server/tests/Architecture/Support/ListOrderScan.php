<?php

declare(strict_types=1);

namespace Tests\Architecture\Support;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Reads of a piece of a list (a limit, an offset, a page) whose order leaves rows of one moment in any order. It looks at the whole
 * chain of calls up to the one that fetches, and at ORDER BY ... LIMIT in SQL text. The order is firm when its last column is an id
 * and goes the same way as the column before it. An order the chain does not show counts as missing: write it where the limit stands.
 */
final class ListOrderScan
{
    private const array ORDERS = ['orderby', 'orderbydesc', 'latest', 'oldest', 'orderbyraw'];

    private const array PIECES = ['limit', 'take', 'offset', 'skip', 'forpage', 'paginate', 'simplepaginate', 'cursorpaginate'];

    /** After one of these the rows are in PHP, and a take() is no limit of a query any more. */
    private const array FETCHES = ['get', 'pluck', 'all', 'first', 'firstorfail', 'find', 'value', 'cursor', 'collect', 'map', 'concat', 'sortby'];

    /** What makes a chain a query, when it shows no order. */
    private const array QUERY_WORDS = ['query', 'table', 'where', 'wherein', 'wherenull', 'wherenotnull', 'wherenotin', 'whereraw', 'get', 'tobase', 'paginate'];

    /**
     * @param  list<string>  $files  absolute paths
     * @return list<string> "app/....php:line what is wrong", sorted
     */
    public static function loose(array $files): array
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $find = new NodeFinder;
        $loose = [];
        foreach ($files as $file) {
            $tree = $parser->parse((string) file_get_contents($file)) ?? [];
            $inner = [];
            /** @var list<Expr\MethodCall|Expr\NullsafeMethodCall> $calls */
            $calls = $find->find($tree, static fn (Node $node): bool => $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall);
            foreach ($calls as $call) {
                $inner[spl_object_id($call->var)] = true;
            }
            foreach ($calls as $call) {
                if (! isset($inner[spl_object_id($call)]) && ($problem = self::ofChain($call)) !== null) {
                    $loose[] = self::where($file, $problem[1]).' '.$problem[0];
                }
            }
            /** @var list<Scalar\String_|Scalar\InterpolatedString> $texts */
            $texts = $find->find($tree, static fn (Node $node): bool => $node instanceof Scalar\String_ || $node instanceof Scalar\InterpolatedString);
            foreach ($texts as $text) {
                foreach (self::ofSql(self::words($text)) as $problem) {
                    $loose[] = self::where($file, $text->getStartLine()).' '.$problem;
                }
            }
        }
        sort($loose);

        return $loose;
    }

    /** @return array{0: string, 1: int}|null what is wrong, and the line of the limit */
    private static function ofChain(Expr\MethodCall|Expr\NullsafeMethodCall $last): ?array
    {
        $chain = [];
        $node = $last;
        while ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            array_unshift($chain, $node);
            $node = $node->var;
        }
        $isQuery = $node instanceof Expr\StaticCall;
        $orders = [];
        $line = null;
        foreach ($chain as $call) {
            $name = $call->name instanceof Node\Identifier ? $call->name->toLowerString() : '';
            $isQuery = $isQuery || in_array($name, self::QUERY_WORDS, true);
            if ($name === 'reorder') {
                $orders = [];
            }
            if (in_array($name, self::ORDERS, true) || ($name === 'reorder' && $call->getRawArgs() !== [])) {
                array_push($orders, ...self::columns($name, $call->getArgs()));
            }
            if (in_array($name, self::PIECES, true) && self::isMany($name, $call)) {
                $line = $call->name->getStartLine();
            }
            if (in_array($name, self::FETCHES, true)) {
                break;
            }
        }
        if ($line === null || ($orders === [] && ! $isQuery)) {
            return null;
        }
        $problem = self::problem($orders);

        return $problem === null ? null : [$problem, $line];
    }

    /** @return list<string> */
    private static function ofSql(string $sql): array
    {
        $problems = [];
        preg_match_all('/\bLIMIT (?!1\b)/', $sql, $limits, PREG_OFFSET_CAPTURE);
        foreach ($limits[0] as [, $at]) {
            $before = substr($sql, 0, $at);
            // The order of this very SELECT: none of another one, and none that stands in brackets before it.
            $order = preg_match('/.*\bORDER BY\s((?:(?!\bSELECT\b).)+)$/s', $before, $found) === 1 ? $found[1] : null;
            $problems[] = self::problem($order === null ? [] : self::ofText((string) preg_replace('/\sOFFSET \S+\s*$/', '', $order)));
        }

        return array_values(array_filter($problems));
    }

    /** @param list<array{0: string, 1: bool}> $orders column, descending */
    private static function problem(array $orders): ?string
    {
        if ($orders === []) {
            return 'no order';
        }
        [$column, $descending] = $orders[count($orders) - 1];
        if (preg_match('/(^|[._])id$/', $column) !== 1) {
            return "ends with {$column}";
        }
        $before = $orders[count($orders) - 2] ?? null;

        return $before === null || $before[1] === $descending ? null : "{$column} goes the other way than {$before[0]}";
    }

    /**
     * @param  array<Node\Arg>  $arguments
     * @return list<array{0: string, 1: bool}>
     */
    private static function columns(string $name, array $arguments): array
    {
        $given = $arguments[0]->value ?? null;
        $text = $given instanceof Scalar\String_ || $given instanceof Scalar\InterpolatedString ? self::words($given) : '(not written here)';
        if ($name === 'orderbyraw') {
            return self::ofText($text);
        }
        $way = $arguments[1]->value ?? null;
        $descending = in_array($name, ['orderbydesc', 'latest'], true) || ($way instanceof Scalar\String_ && strtolower($way->value) === 'desc');

        return [[$given === null ? 'created_at' : $text, $descending]];
    }

    /** @return list<array{0: string, 1: bool}> the columns of an ORDER BY; a comma inside brackets separates nothing */
    private static function ofText(string $order): array
    {
        $columns = [];
        foreach (preg_split('/,(?![^()]*\))/', $order) ?: [] as $part) {
            $part = trim((string) preg_replace('/\s+NULLS\s+(FIRST|LAST)$/i', '', trim((string) preg_replace('/\s+/', ' ', $part))));
            $columns[] = [(string) preg_replace('/\s+(ASC|DESC)$/i', '', $part), preg_match('/\sDESC$/i', $part) === 1];
        }

        return $columns;
    }

    private static function words(Scalar\String_|Scalar\InterpolatedString $text): string
    {
        return $text instanceof Scalar\String_ ? $text->value : implode('', array_map(
            static fn (Node $part): string => $part instanceof Node\InterpolatedStringPart ? $part->value : '(value)', $text->parts));
    }

    /** One row is no list, and a forPage() without a number is a method of our own. */
    private static function isMany(string $name, Expr\MethodCall|Expr\NullsafeMethodCall $call): bool
    {
        $count = $call->getRawArgs()[0] ?? null;
        if ($count === null) {
            return str_ends_with($name, 'paginate');
        }

        return ! ($count instanceof Node\Arg && $count->value instanceof Scalar\Int_ && $count->value->value === 1);
    }

    private static function where(string $file, int $line): string
    {
        return substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', dirname(__DIR__, 3))) + 1).":{$line}";
    }
}
