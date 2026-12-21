<?php

declare(strict_types=1);

namespace Database\Factories\Admin;

use App\Models\User;
use App\Modules\Admin\Models\CmsEntry;
use App\Modules\Admin\Models\CmsEntryVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Default: the next version of a new draft entry, one paragraph block (the block shape of plan-WP-09 decision 39),
 * edited by a staff login.
 *
 * @extends Factory<CmsEntryVersion>
 */
final class CmsEntryVersionFactory extends Factory
{
    protected $model = CmsEntryVersion::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'entry_id' => CmsEntry::factory(),
            'version' => fn (array $attributes): int => (int) CmsEntryVersion::query()->where('entry_id', $attributes['entry_id'])->max('version') + 1,
            'title' => 'Sample title',
            'summary' => 'Sample summary',
            'blocks' => [['type' => 'paragraph', 'spans' => [['text' => 'Sample text']]]],
            'seo' => ['title' => null, 'description' => null],
            'edited_by' => User::factory()->kind('staff'),
        ];
    }
}
