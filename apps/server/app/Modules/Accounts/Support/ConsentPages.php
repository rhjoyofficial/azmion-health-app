<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\ConsentDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Page shapes of the consent documents and the area pickers (types/auth-pages.d.ts ConsentDocument, sign-up details). */
final class ConsentPages
{
    /** The legal draft mark the seeded texts carry until AD-36 replaces them (FR-WEB-03). */
    public const string DRAFT_MARK = '[DRAFT]';

    /**
     * @param  Collection<string, ConsentDocument>  $documents
     * @return list<array{key: string, version: int, required: bool, title: string, body: list<string>, isDraft: bool}>
     */
    public static function documents(Collection $documents, bool $withChanges = false): array
    {
        return array_values($documents->values()->map(function (ConsentDocument $doc) use ($withChanges): array {
            $body = (string) $doc->body;
            $row = [
                'key' => (string) $doc->key,
                'version' => $doc->version,
                'required' => $doc->is_required,
                'title' => (string) $doc->title,
                'body' => array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', $body) ?: []), fn (string $p): bool => $p !== '')),
                'isDraft' => str_contains($body, self::DRAFT_MARK),
            ];

            return $withChanges ? $row + ['changes' => []] : $row;
        })->all());
    }

    /** @return array{districts: list<array{id: string, name: string}>, upazilas: list<array{id: string, districtId: string, name: string}>} */
    public static function areas(string $locale): array
    {
        $name = $locale === 'en' ? 'name_en' : 'name_bn';
        $districts = DB::table('areas')->where('level', 'district')->orderBy($name)->get(['id', $name]);
        $upazilas = DB::table('areas')->where('level', 'upazila')->orderBy($name)->get(['id', 'parent_id', $name]);

        return [
            'districts' => array_values($districts->map(fn (object $a): array => ['id' => (string) $a->id, 'name' => (string) $a->{$name}])->all()),
            'upazilas' => array_values($upazilas->map(fn (object $a): array => ['id' => (string) $a->id, 'districtId' => (string) $a->parent_id, 'name' => (string) $a->{$name}])->all()),
        ];
    }
}
