<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Areas\AreaTree;
use App\Modules\Accounts\Models\ConsentDocument;
use Illuminate\Support\Collection;

/** Page shapes of the consent documents and the area pickers (types/auth-pages.d.ts ConsentDocument, sign-up details). */
final class ConsentPages
{
    /** The legal draft mark the seeded texts carry until AD-36 replaces them (FR-WEB-03). */
    public const string DRAFT_MARK = '[DRAFT]';

    /**
     * @param  Collection<string, ConsentDocument>  $documents
     * @return list<array{key: string, version: int, locale: string, required: bool, title: string, body: list<string>, isDraft: bool}>
     */
    public static function documents(Collection $documents, bool $withChanges = false): array
    {
        return array_values($documents->values()->map(function (ConsentDocument $doc) use ($withChanges): array {
            $body = (string) $doc->body;
            $row = [
                'key' => (string) $doc->key,
                'version' => $doc->version,
                // Sent back as `shownLocale` with the ticks: the consent names the words in this language.
                'locale' => (string) $doc->locale,
                'required' => $doc->is_required,
                'title' => (string) $doc->title,
                'body' => self::paragraphs($body),
                'isDraft' => str_contains($body, self::DRAFT_MARK),
            ];

            return $withChanges ? $row + ['changes' => []] : $row;
        })->all());
    }

    /**
     * The words of a text as the pages take them: one entry a paragraph, cut at empty lines. The one place that splits.
     *
     * @return list<string>
     */
    public static function paragraphs(string $body): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', $body) ?: []), fn (string $p): bool => $p !== ''));
    }

    /**
     * The district and upazila lists of the sign-up form, each in name order, read through Core's AreaTree (plan-WP-08
     * step 1, plan-WP-09 decision 24: only Admin and the tree's reader touch the `areas` table).
     *
     * @return array{districts: list<array{id: string, name: string}>, upazilas: list<array{id: string, districtId: string, name: string}>}
     */
    public static function areas(string $locale): array
    {
        $districts = [];
        $upazilas = [];
        foreach (app(AreaTree::class)->tree() as $division) {
            foreach ($division->children as $district) {
                $districts[] = ['id' => $district->id, 'name' => $district->name($locale)];
                foreach ($district->children as $upazila) {
                    $upazilas[] = ['id' => $upazila->id, 'districtId' => $district->id, 'name' => $upazila->name($locale)];
                }
            }
        }
        $byName = fn (array $a, array $b): int => strcmp($a['name'], $b['name']);
        usort($districts, $byName);
        usort($upazilas, $byName);

        return ['districts' => $districts, 'upazilas' => $upazilas];
    }
}
