<?php

declare(strict_types=1);

namespace Database\Factories\Admin;

use App\Core\Time\Clock;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default: an English blog post in draft with no version yet. `published()` adds version 1 and publishes it
 * (the entry must exist before its version, and a published entry names a version of its own). `cms_entries` carries
 * a row version held by the database (plan-WP-09 decision 53): the pointers are set with the query builder, so
 * `updated_at` is left to the trigger and never written by hand (plan-WP-09 Risks, test traps on the guarded tables).
 *
 * @extends Factory<CmsEntry>
 */
final class CmsEntryFactory extends Factory
{
    protected $model = CmsEntry::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => 'post',
            'slug' => 'sample-post-'.Str::lower(Str::random(10)),
            'locale' => 'en',
            'is_legal_draft' => false,
            'status' => 'draft',
        ];
    }

    public function published(): static
    {
        return $this->afterCreating(function (CmsEntry $entry): void {
            $version = CmsEntryVersion::factory()->create(['entry_id' => $entry->id, 'version' => 1]);
            DB::table('cms_entries')->where('id', $entry->id)->update([
                'status' => 'published',
                'published_version_id' => $version->id,
                'published_at' => app(Clock::class)->now()->format('Y-m-d H:i:s.uP'),
            ]);
            $entry->refresh();
        });
    }
}
