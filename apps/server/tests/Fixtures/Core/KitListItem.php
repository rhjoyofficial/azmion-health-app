<?php

declare(strict_types=1);

namespace Tests\Fixtures\Core;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Test-only row for ListQuery. Ids are random (v4), so id order and time order disagree on purpose.
 *
 * @property string $id
 * @property string $status
 * @property int $rank
 * @property string $title
 */
final class KitListItem extends Model
{
    use HasUuids;

    protected $table = 'kit_list_items';

    protected $guarded = [];

    public static function createTable(): void
    {
        DB::statement('CREATE TABLE kit_list_items (
            id uuid PRIMARY KEY,
            status text NOT NULL,
            rank integer NOT NULL,
            title text NOT NULL,
            created_at timestamptz NOT NULL,
            updated_at timestamptz NOT NULL
        )');
        DB::statement('CREATE INDEX kit_list_items_created_id ON kit_list_items (created_at, id)');
    }
}
