<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models;

use App\Core\Database\ModuleRecord;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\Admin\QualityReviewFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A medical-quality review of one sampled consult by one reviewer (spec/02 quality_reviews, FR-ADM-06).
 * criteria is the list of questions as it was when the review was handed out, scores the answer to each of them; both points and scores
 * are empty until it is done (plan-WP-16 decision 38). Comments are encrypted.
 * consult_id points at the Calls module: a uuid attribute.
 * Plain model (plan-WP-03 decision 8): no business rule here; the module's Actions own the rules.
 *
 * @property string $id
 * @property string $consult_id
 * @property string $sample_batch
 * @property string|null $reviewer_id null: no medical lead may judge it now, it waits
 * @property list<string> $criteria
 * @property array<string, string>|null $scores
 * @property int|null $total_score
 * @property CarbonImmutable $assigned_at
 * @property string|null $comments_enc
 * @property string $status
 * @property CarbonImmutable|null $done_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[UseFactory(QualityReviewFactory::class)]
final class QualityReview extends Model
{
    /** @use HasFactory<QualityReviewFactory> */
    use HasFactory, ModuleRecord;

    protected $table = 'quality_reviews';

    protected $guarded = [];

    protected $hidden = ['comments_enc'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'criteria' => 'array',
            'scores' => 'array',
            'assigned_at' => 'immutable_datetime',
            'total_score' => 'integer',
            'comments_enc' => 'encrypted',
            'done_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
