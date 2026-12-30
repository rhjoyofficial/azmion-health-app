<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Foundation\Support\PermissionSet;
use App\Modules\Support\Models\Review;
use App\Modules\Support\Support\ReviewDesk;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * What doctors wrote about consults they gave, after one of us let it through (DA-50, plan-WP-15 decision 37). For operations and the medical
 * lead, who may not decide about reviews: this list only reads. The patient is not named.
 */
final class ListDoctorNotes
{
    private const array READERS = ['ADM', 'OPS', 'ML'];

    public function __construct(private readonly PermissionSet $roles) {}

    /** @return Paginated<array<string, mixed>> */
    public function handle(User $staff, Request $request): Paginated
    {
        if (array_intersect(self::READERS, $this->roles->rolesFor($staff)) === []) {
            throw new NotFoundHttpException;
        }
        $page = ListQuery::from($request)->defaultSort('-created_at')->cursor(ReviewDesk::of($staff)->where('author_side', 'doctor')->where('status', 'approved'));
        $doctors = DB::table('doctors')->whereIn('id', array_unique(array_column($page->data, 'doctor_id')))->whereNull('erased_at')->pluck('full_name', 'id')->all();

        return $page->through(fn (Review $one): array => [
            'id' => $one->id,
            'words' => $one->comment_enc,
            'doctor' => $doctors[$one->doctor_id] ?? null,
            'givenAt' => $one->created_at->toIso8601ZuluString(),
        ]);
    }
}
