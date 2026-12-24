<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Files\Bucket;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The files of an application, or of a doctor who left, that are still in the storage (plan-WP-11 decisions 19 and 58): what
 * the rows point at, and whatever the login put into the two folders of this doctor. The folders matter: the small copy of a photo has no row that points at
 * it, and a page that was taken out earlier may have outlived its row because the storage refused that day.
 */
final class ApplicationFiles
{
    /** @return list<string> file ids; asked before the rows go */
    public static function of(string $doctorId): array
    {
        $linked = DB::table('doctor_credentials')->where('doctor_id', $doctorId)->select('file_id')
            ->union(DB::table('doctor_credential_files as p')->join('doctor_credentials as c', 'c.id', '=', 'p.credential_id')->where('c.doctor_id', $doctorId)->select('p.file_id'))
            ->union(DB::table('doctors')->where('id', $doctorId)->whereNotNull('photo_file_id')->select('photo_file_id'))
            ->union(DB::table('doctors')->where('id', $doctorId)->whereNotNull('pending_photo_file_id')->select('pending_photo_file_id'));

        $ids = DB::table('files')->whereNull('deleted_at')->whereIn('id', $linked)->pluck('id')
            ->merge(self::inFolders()->where('d.id', $doctorId)->pluck('f.id'))->unique()->sort()->values();

        return array_values($ids->map(fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * The files that outlived their erasure. Which doctors were erased, or left, stands in the log: its row names the rule too.
     *
     * @return array<string, list<string>> doctor id => file ids
     */
    public static function leftBehind(): array
    {
        $left = [];
        foreach (self::inFolders()
            ->whereExists(fn (Builder $log) => $log->selectRaw('1')->from('deletion_logs as g')->where('g.data_type', 'doctors')->whereColumn('g.record_id', 'd.id'))
            ->orderBy('f.id')->get(['d.id as doctor', 'f.id as file']) as $row) {
            $left[(string) $row->doctor][] = (string) $row->file;
        }

        return $left;
    }

    /** Is another document or photo still showing this file? */
    public static function isInUse(string $fileId): bool
    {
        return DB::table('doctor_credentials')->where('file_id', $fileId)->exists()
            || DB::table('doctor_credential_files')->where('file_id', $fileId)->exists()
            || DB::table('doctors')->where('photo_file_id', $fileId)->orWhere('pending_photo_file_id', $fileId)->exists();
    }

    private static function inFolders(): Builder
    {
        return DB::table('doctors as d')->join('files as f', 'f.uploaded_by', '=', 'd.user_id')->whereNull('f.deleted_at')
            ->whereRaw("((f.bucket = ? AND starts_with(f.object_key, 'doctor-credentials/' || d.id || '/'))
                OR (f.bucket = ? AND starts_with(f.object_key, 'doctors/' || d.id || '/')))", [Bucket::Vault->value, Bucket::PublicMedia->value]);
    }
}
