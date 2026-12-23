<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Ui\Words;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What both writes of the catalogue share (plan-WP-11 decision 25): one save at a time, and a name that is there only once.
 */
final class Catalogue
{
    /**
     * One save of a department or a speciality at a time. The rules look at other rows ("the last one for general practice",
     * "no active speciality left"), so two saves that are each fine alone must not pass side by side. The list is short and
     * changes rarely. Call it first in the transaction.
     */
    public static function lock(): void
    {
        DB::update('UPDATE departments SET updated_at = updated_at');
    }

    /**
     * @param  'departments'|'specialities'  $table
     * @param  array{name_en: string, name_bn: string}  $names
     *
     * @throws ValidationException on name_en or name_bn
     */
    public static function assertNamesFree(string $table, array $names, ?string $exceptId): void
    {
        foreach (['name_en', 'name_bn'] as $column) {
            $taken = DB::table($table)->whereRaw("lower({$column}) = lower(?)", [$names[$column]])
                ->when($exceptId !== null, fn ($query) => $query->where('id', '<>', $exceptId))->exists();
            if ($taken) {
                throw ValidationException::withMessages([$column => [Words::get('fees.error.name_taken')]]);
            }
        }
    }

    /** @throws ValidationException on reason: switching something off is always explained */
    public static function assertReason(?string $reason): string
    {
        $reason = trim((string) $reason);

        return $reason !== '' ? $reason : throw ValidationException::withMessages(['reason' => [Words::get('fees.error.reason')]]);
    }
}
