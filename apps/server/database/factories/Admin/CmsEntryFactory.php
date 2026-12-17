<?php

declare(strict_types=1);

namespace Database\Factories\Admin;

use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Default: an English blog post in draft with no version yet. `published()` adds version 1 and publishes it
 * (the entry must exist before its version, and a published entry names a version of its own).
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
            $entry->update([
                'status' => 'published',
                'published_version_id' => $version->id,
                'published_at' => CarbonImmutable::now(),
            ]);
        });
    }
}
