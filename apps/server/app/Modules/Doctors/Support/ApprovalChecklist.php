<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;

/**
 * The list a reviewer ticks before an approval: the setting `doctors.approval_checklist` (plan-WP-11 decision 20). An item
 * has no id of its own, so its key is made from its words: when somebody changes an item while a page is open, the old tick
 * no longer fits and the approval is refused, instead of a tick for one thing being kept for another.
 *
 * What is stored with the decision has the words of that day in it, so a later change of the setting rewrites nothing.
 *
 * @phpstan-type Item array{key: string, text: string}
 * @phpstan-type TickedItem array{key: string, text: string, is_ticked: bool}
 */
final class ApprovalChecklist
{
    /**
     * The items that come with the product, as they stand in the setting => the end of their key `doctors_admin.checklist.item.*`.
     * A page shows these in its own language. An item an admin wrote has one language, and is shown as it was written.
     */
    private const array OWN_ITEMS = [
        'BMDC number checked' => 'number',
        // As the first decisions stored it.
        'BMDC number checked (Sample)' => 'number',
        'degree certificate seen' => 'degree',
        'NID seen' => 'nid',
        'photo matches' => 'photo',
        'speciality evidence' => 'speciality',
        'signed terms' => 'terms',
    ];

    public function __construct(private readonly SettingsService $settings) {}

    /** @return list<Item> straight from the database: a decision must not go by a cached list */
    public function items(): array
    {
        $texts = $this->settings->fresh('doctors.approval_checklist');
        $items = [];
        foreach (is_array($texts) ? $texts : [] as $text) {
            $items[] = ['key' => self::key((string) $text), 'text' => (string) $text];
        }

        return $items;
    }

    /** @return list<Item> the items in the language of the page; the keys are those of items() */
    public function forPage(): array
    {
        return array_map(fn (array $item): array => [...$item, 'text' => self::words($item['text'])], $this->items());
    }

    /**
     * @param  list<string>  $keys  the ticks as they came back
     * @return list<TickedItem>
     */
    public function ticked(array $keys): array
    {
        return array_map(fn (array $item): array => [...$item, 'is_ticked' => in_array($item['key'], $keys, true)], $this->items());
    }

    /**
     * The items of a stored decision as a page shows them; a row of an older shape gives none.
     *
     * @param  array<array-key, mixed>|null  $stored  `doctor_approval_reviews.checklist`
     * @return list<array{text: string, isTicked: bool}>
     */
    public static function shown(?array $stored): array
    {
        $shown = [];
        foreach (is_array($stored['items'] ?? null) ? $stored['items'] : [] as $item) {
            if (is_array($item) && is_string($item['text'] ?? null)) {
                $shown[] = ['text' => self::words($item['text']), 'isTicked' => ($item['is_ticked'] ?? false) === true];
            }
        }

        return $shown;
    }

    private static function words(string $text): string
    {
        return isset(self::OWN_ITEMS[$text]) ? Words::get('doctors_admin.checklist.item.'.self::OWN_ITEMS[$text]) : $text;
    }

    private static function key(string $text): string
    {
        return substr(hash('sha256', $text), 0, 16);
    }
}
