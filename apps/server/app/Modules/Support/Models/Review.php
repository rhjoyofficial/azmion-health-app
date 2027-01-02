<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Support\ReviewFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A review after a consult (spec/02 reviews, FR-NTF-06, DR-17, plan-WP-15 decisions 35 to 39): one per side per consult; only the patient
 * side gives stars. `comment_enc` is what was written, `comment` what the public may read of it, which is all of it or nothing.
 * consult_id and doctor_id point at other modules: uuid attributes (module rule).
 * Plain model (plan-WP-03 decision 8): no business rule here; the guard of the table and the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property string $doctor_id
 * @property string $author_user_id
 * @property string $author_side
 * @property int|null $rating
 * @property string|null $comment_enc
 * @property string|null $comment
 * @property string $status
 * @property string|null $words_left_out
 * @property string|null $reject_reason
 * @property string|null $moderated_by
 * @property CarbonImmutable|null $moderated_at
 * @property CarbonImmutable|null $taken_down_at
 * @property CarbonImmutable|null $counted_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(ReviewFactory::class)]
final class Review extends Model
{
    /** @use HasFactory<ReviewFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'reviews';

    protected $guarded = [];

    protected $hidden = ['comment_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'comment_enc' => 'encrypted',
            'moderated_at' => 'immutable_datetime',
            'taken_down_at' => 'immutable_datetime',
            'counted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by');
    }
}
