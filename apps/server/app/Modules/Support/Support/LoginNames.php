<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use Illuminate\Support\Facades\DB;

/** What our people read as the name of a login: a patient, a doctor, a colleague. An erased one has none. */
final class LoginNames
{
    /**
     * @param  array<array-key, string|null>  $userIds
     * @return array<string, string> by login; no entry = nothing is known
     */
    public static function of(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));
        if ($ids === []) {
            return [];
        }

        return [
            ...DB::table('persons')->whereIn('user_id', $ids)->whereNotNull('display_name')->pluck('display_name', 'user_id')->all(),
            ...DB::table('doctors')->whereIn('user_id', $ids)->whereNull('erased_at')->pluck('full_name', 'user_id')->all(),
            ...DB::table('staff_profiles')->whereIn('user_id', $ids)->pluck('display_name', 'user_id')->all(),
        ];
    }

    /**
     * @param  array<array-key, string|null>  $doctorIds
     * @return array<string, string> by doctor; no entry = none, or they are erased
     */
    public static function ofDoctors(array $doctorIds): array
    {
        return DB::table('doctors')->whereIn('id', array_values(array_unique(array_filter($doctorIds))))->whereNull('erased_at')->pluck('full_name', 'id')->all();
    }

    /**
     * Our doctors by a piece of the name or the number of the register.
     *
     * @return list<array{id: string, name: string, register: string}>
     */
    public static function doctorsLike(string $asked, int $most): array
    {
        $like = '%'.addcslashes(trim($asked), '%_\\').'%';
        $found = DB::table('doctors')->whereNull('erased_at')->whereRaw("(full_name ILIKE ? ESCAPE '\\' OR bmdc_number ILIKE ? ESCAPE '\\')", [$like, $like])
            ->orderBy('full_name')->orderBy('id')->limit($most)->get(['id', 'full_name', 'bmdc_number']);

        return array_values($found->map(fn (object $one): array => ['id' => $one->id, 'name' => $one->full_name, 'register' => $one->bmdc_number])->all());
    }

    /** The login of one of our doctors; null: there is none, or they are erased. */
    public static function ofDoctor(string $doctorId): ?string
    {
        return DB::table('doctors')->where('id', $doctorId)->whereNull('erased_at')->value('user_id');
    }
}
