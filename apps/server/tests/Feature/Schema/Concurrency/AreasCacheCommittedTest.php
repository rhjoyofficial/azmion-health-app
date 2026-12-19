<?php

declare(strict_types=1);

use App\Core\Areas\AreaTree;
use App\Core\Http\ETag;
use App\Models\User;
use App\Modules\Admin\Actions\SetCoverage;
use App\Modules\Admin\Actions\UpdateArea;
use App\Modules\Admin\Models\Area;
use App\Modules\Admin\Support\CachedAreaTree;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommittedChild;
use Tests\Support\ContentFixtures;

/*
 * The areas cache, proven with real commits (plan-WP-09 decisions 5b and 24). CachedAreaTree sits in front of the
 * base's PlainAreaTree as the bound AreaTree, in the VersionedCache group `areas`; every area write changes the token
 * after its commit. Inside the RefreshDatabase transaction the cache reads through and stores nothing, so only a test
 * that commits can show a real hit: this one runs in a forked child with its own connection, on the file store. The
 * first read stores plain arrays; a change made behind the cache's back is not seen (a hit that survived the
 * serializing store, by this reader and by a new one); a real Action write is seen at once by both.
 */

it('stores the tree and an upazila in the file cache, serves them again, and drops them when an area write commits', function (): void {
    $marker = CommittedChild::marker();
    $cacheDir = storage_path('framework/cache/test-areas-committed-'.bin2hex(random_bytes(4)));

    try {
        $seen = CommittedChild::run($cacheDir, function (): array {
            $tree = ContentFixtures::tree(prefix: 'CC');
            $amtali = $tree['upazilas'][0];
            Auth::setUser(User::factory()->kind('staff')->create());
            $reader = app(AreaTree::class);
            $name = fn (AreaTree $t): ?string => collect($t->tree())->firstWhere('id', $tree['division']->id)?->children[0]->children[0]->nameEn;

            $first = [$name($reader), $reader->findUpazila($amtali->id)?->upazila->nameEn];
            DB::table('areas')->where('id', $amtali->id)->update(['name_en' => 'Behind the cache']);

            $values = [
                'bound' => $reader instanceof CachedAreaTree,
                'first' => $first,
                'hit' => [$name($reader), $reader->findUpazila($amtali->id)?->upazila->nameEn],
                'hit_other_request' => [$name(app()->build(CachedAreaTree::class)), app()->build(CachedAreaTree::class)->findUpazila($amtali->id)?->upazila->nameEn],
                'in_transaction' => DB::transactionLevel(),
            ];

            app(UpdateArea::class)->handle($amtali->id, ['name_bn' => 'আমতলী', 'name_en' => 'Amtali Upazila', 'sort' => 1], (string) ETag::of('areas', $amtali->id), 'Committed cache test');
            $afterRename = [$name($reader), $reader->findUpazila($amtali->id)?->upazila->nameEn, $name(app()->build(CachedAreaTree::class))];

            $district = Area::query()->findOrFail($tree['districts'][0]->id);
            app(SetCoverage::class)->handle([['area_id' => $district->id, 'in_coverage' => false, 'version' => (string) ETag::of('areas', $district->id)]], 'Committed cache test');

            return $values + [
                'after_rename' => $afterRename,
                'after_coverage' => [$reader->findUpazila($amtali->id)?->upazila->inCoverage, app()->build(CachedAreaTree::class)->findUpazila($amtali->id)?->district->inCoverage],
            ];
        });

        expect($seen)->toBe([
            'bound' => true,
            'first' => ['Amtali', 'Amtali'],
            'hit' => ['Amtali', 'Amtali'],
            'hit_other_request' => ['Amtali', 'Amtali'],
            'in_transaction' => 0,
            'after_rename' => ['Amtali Upazila', 'Amtali Upazila', 'Amtali Upazila'],
            'after_coverage' => [false, false],
        ]);
    } finally {
        CommittedChild::cleanUp($marker, $cacheDir);
    }

    expect(DB::table('areas')->where('code', 'like', 'CC-%')->exists())->toBeFalse();
});
