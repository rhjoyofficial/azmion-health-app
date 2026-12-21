<?php

declare(strict_types=1);

use App\Core\Areas\AreaNode;
use App\Core\Areas\AreaTree;
use App\Core\Areas\PlainAreaTree;
use App\Core\Areas\UpazilaPlace;
use App\Modules\Admin\Support\CachedAreaTree;
use Database\Seeders\Admin\AreaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * AreaTree (shared base of WP-08 and WP-09, piece 5; plan-WP-09 decision 24, plan-WP-08 decision 5): the read-only
 * division > district > upazila tree and "find one upazila". Every upazila is listed with its in_coverage flag,
 * covered or not: a person outside coverage still picks their upazila (BR-14, PA-20); coverage is a booking question.
 */

/** One more area row under $parentCode; returns its id. */
function areaTreeAdd(string $code, string $level, string $parentCode, string $nameEn, string $nameBn, int $sort, bool $covered = false): string
{
    $id = (string) Str::uuid7();
    DB::table('areas')->insert([
        'id' => $id, 'code' => $code, 'level' => $level, 'name_en' => $nameEn, 'name_bn' => $nameBn, 'sort' => $sort,
        'in_coverage' => $covered, 'parent_id' => DB::table('areas')->where('code', $parentCode)->value('id'),
    ]);

    return $id;
}

beforeEach(function (): void {
    // Reference rows: Bangladesh > Barishal > Barguna > 6 upazilas, all in coverage.
    (new AreaSeeder)->run();
    // A second division with a district and two upazilas outside coverage, and a union below an upazila.
    areaTreeAdd('T-30', 'division', 'BD', 'Dhaka', 'ঢাকা', 2);
    areaTreeAdd('T-3026', 'district', 'T-30', 'Dhaka', 'ঢাকা', 1);
    $this->savar = areaTreeAdd('T-302672', 'upazila', 'T-3026', 'Savar', 'সাভার', 2);
    $this->dhamrai = areaTreeAdd('T-302614', 'upazila', 'T-3026', 'Dhamrai', 'ধামরাই', 1);
    $this->union = areaTreeAdd('T-30267211', 'union', 'T-302672', 'Ashulia', 'আশুলিয়া', 1);
    // The plain reader itself, not whatever is bound: these tests hold what it does (one query, nothing held back).
    $this->tree = app(PlainAreaTree::class);
});

it('is a contract that only reads', function (): void {
    $methods = array_map(fn (ReflectionMethod $method): string => $method->getName(), (new ReflectionClass(AreaTree::class))->getMethods());

    expect($methods)->toEqualCanonicalizing(['tree', 'findUpazila'])
        ->and($this->tree)->toBeInstanceOf(AreaTree::class)
        ->and((new ReflectionClass(PlainAreaTree::class))->isFinal())->toBeTrue();
});

it('is bound to the plain reader until a module binds another', function (): void {
    // WP-09 binds its cached reader in front (plan-WP-09 decision 24) and changes this one line to that class.
    expect(app(AreaTree::class))->toBeInstanceOf(CachedAreaTree::class)
        ->and(app(AreaTree::class))->toBe(app(AreaTree::class));
});

it('gives divisions, their districts and their upazilas, in the order of sort', function (): void {
    $tree = $this->tree->tree();

    expect($tree)->toHaveCount(2)->each->toBeInstanceOf(AreaNode::class)
        ->and(array_map(fn (AreaNode $node): string => $node->nameEn, $tree))->toBe(['Barishal', 'Dhaka'])
        ->and(array_map(fn (AreaNode $node): string => $node->level, $tree))->toBe(['division', 'division']);

    [$barishal, $dhaka] = $tree;
    expect(array_map(fn (AreaNode $node): string => $node->level.':'.$node->nameEn, $barishal->children))->toBe(['district:Barguna'])
        ->and(array_map(fn (AreaNode $node): string => $node->nameEn, $barishal->children[0]->children))
        ->toBe(['Amtali', 'Bamna', 'Barguna Sadar', 'Betagi', 'Patharghata', 'Taltali'])
        ->and(array_map(fn (AreaNode $node): string => $node->level.':'.$node->nameEn, $dhaka->children[0]->children))
        ->toBe(['upazila:Dhamrai', 'upazila:Savar']);
});

it('lists every upazila with its coverage flag, covered or not', function (): void {
    $upazilas = [];
    foreach ($this->tree->tree() as $division) {
        foreach ($division->children as $district) {
            foreach ($district->children as $upazila) {
                $upazilas[$upazila->nameEn] = $upazila->inCoverage;
            }
        }
    }

    expect($upazilas)->toBe([
        'Amtali' => true, 'Bamna' => true, 'Barguna Sadar' => true, 'Betagi' => true, 'Patharghata' => true, 'Taltali' => true,
        'Dhamrai' => false, 'Savar' => false,
    ]);
});

it('carries id, code, both names, the order and the stored coverage flag of each node', function (): void {
    // The seeder stores the district and the division covered (plan-WP-09 decision 23); store them off here, so this
    // case still proves the reader gives the stored flag and works nothing out from the children.
    DB::table('areas')->whereIn('code', ['10', '1004'])->update(['in_coverage' => false]);
    $division = $this->tree->tree()[0];
    $district = $division->children[0];
    $upazila = $district->children[0];

    expect($upazila->id)->toBe(DB::table('areas')->where('code', '100409')->value('id'))
        ->and([$upazila->code, $upazila->nameEn, $upazila->nameBn, $upazila->sort, $upazila->children])->toBe(['100409', 'Amtali', 'আমতলী', 1, []])
        ->and($upazila->name('bn'))->toBe('আমতলী')
        ->and($upazila->name('en'))->toBe('Amtali')
        ->and([$division->code, $district->code])->toBe(['10', '1004'])
        // A district and a division carry their own stored flag (WP-09 keeps it equal to "an upazila below is
        // covered", plan-WP-09 decision 22). The reader does not work it out: it gives what the row says.
        ->and([$division->inCoverage, $district->inCoverage, $upazila->inCoverage])->toBe([false, false, true]);

    DB::table('areas')->where('code', '1004')->update(['in_coverage' => true]);

    expect($this->tree->tree()[0]->children[0]->inCoverage)->toBeTrue()
        ->and($this->tree->tree()[0]->inCoverage)->toBeFalse();
});

it('leaves the country and the unions out of the tree', function (): void {
    $seen = [];
    $walk = function (array $nodes) use (&$walk, &$seen): void {
        foreach ($nodes as $node) {
            $seen[] = $node->level;
            $walk($node->children);
        }
    };
    $walk($this->tree->tree());

    expect(array_values(array_unique($seen)))->toEqualCanonicalizing(['division', 'district', 'upazila']);
});

it('reads the whole tree in one query', function (): void {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->tree->tree();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1);
});

it('finds one upazila with its district and division', function (): void {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $place = $this->tree->findUpazila($this->savar);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($place)->toBeInstanceOf(UpazilaPlace::class)
        ->and($place->upazila->id)->toBe($this->savar)
        ->and([$place->upazila->nameEn, $place->district->nameEn, $place->division->nameEn])->toBe(['Savar', 'Dhaka', 'Dhaka'])
        ->and([$place->upazila->level, $place->district->level, $place->division->level])->toBe(['upazila', 'district', 'division'])
        ->and($place->upazila->inCoverage)->toBeFalse()
        ->and($place->upazila->children)->toBe([])
        ->and($queries)->toHaveCount(1);

    $covered = $this->tree->findUpazila((string) DB::table('areas')->where('code', '100409')->value('id'));
    expect($covered?->upazila->inCoverage)->toBeTrue();
});

it('finds nothing for an id that is not an upazila', function (): void {
    $district = (string) DB::table('areas')->where('code', '1004')->value('id');

    expect($this->tree->findUpazila($district))->toBeNull()
        ->and($this->tree->findUpazila($this->union))->toBeNull()
        ->and($this->tree->findUpazila((string) Str::uuid7()))->toBeNull()
        ->and($this->tree->findUpazila('not-a-uuid'))->toBeNull()
        ->and($this->tree->findUpazila(''))->toBeNull()
        ->and($this->tree->findUpazila($this->savar."' OR '1'='1"))->toBeNull();

    // A text that is not an id never reaches the database: the transaction is still usable afterwards.
    expect(DB::table('areas')->where('id', $this->savar)->exists())->toBeTrue();
});

it('finds an upazila whatever the case of the id', function (): void {
    expect($this->tree->findUpazila(strtoupper($this->savar))?->upazila->id)->toBe($this->savar);
});

it('turns into plain arrays and back, so a cache can hold it (a cache never holds objects here)', function (): void {
    $tree = $this->tree->tree();
    $place = $this->tree->findUpazila($this->dhamrai);
    $arrays = array_map(fn (AreaNode $node): array => $node->toArray(), $tree);

    // Through a real serialise, as a cache store would do it.
    $back = array_map(AreaNode::fromArray(...), unserialize(serialize($arrays), ['allowed_classes' => false]));

    expect($back)->toEqual($tree)
        ->and(UpazilaPlace::fromArray(unserialize(serialize($place->toArray()), ['allowed_classes' => false])))->toEqual($place);
});

it('reads the table again on every call (the plain reader holds nothing back)', function (): void {
    $before = $this->tree->findUpazila($this->savar);
    DB::table('areas')->where('id', $this->savar)->update(['in_coverage' => true, 'name_en' => 'Savar (new)']);

    expect($before?->upazila->inCoverage)->toBeFalse()
        ->and($this->tree->findUpazila($this->savar)?->upazila->inCoverage)->toBeTrue()
        ->and($this->tree->findUpazila($this->savar)?->upazila->nameEn)->toBe('Savar (new)');
});
