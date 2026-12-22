<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Core\Audit\AccessLogger;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Modules\Accounts\Http\Resources\ConsentResource;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The consent history of one person (plan-WP-08 decision 28, FR-ACC-15), newest first and a page at a time: page
 * numbers for the website, a cursor for the app. Whoever asks was let in by the route (manage scope); reading the
 * history of a person who is not one's own writes one row into that person's access log.
 */
final class ConsentHistory
{
    public function __construct(
        private readonly ConsentResource $resource,
        private readonly AccessLogger $accessLog,
    ) {}

    /** @return Paginated<array<string, mixed>> rows of `ConsentHistoryRow` (types/accounts-pages.d.ts) */
    public function forPage(Person $person, PersonBasis $basis, ListQuery $list): Paginated
    {
        $page = $list->defaultSort('-recorded_at')->pages($this->query($person));
        $this->logRead($person, $basis, $page->data);

        // A template type is not widened on return: state the element type.
        /** @var Paginated<array<string, mixed>> $rows */
        $rows = new Paginated(array_map(fn (array $row): array => [
            'id' => $row['id'],
            'documentKey' => $row['document_key'],
            'version' => $row['version'],
            'locale' => $row['locale'],
            'purposes' => $row['purposes'],
            'purpose' => $row['purpose'],
            'action' => $row['action'],
            'method' => $row['method'],
            'context' => $row['context'],
            'givenBy' => $row['given_by'],
            'recordedAt' => $row['recorded_at'],
            'textUrl' => "/app/consent-texts/{$row['document_id']}",
        ], $this->resource->rows(new Collection($page->data))), $page->meta, $page->links);

        return $rows;
    }

    /** @return Paginated<array<string, mixed>> rows of the app (spec/05 M02 `/me/consents`) */
    public function forApi(Person $person, PersonBasis $basis, ListQuery $list): Paginated
    {
        $page = $list->defaultSort('-recorded_at')->cursor($this->query($person));
        $this->logRead($person, $basis, $page->data);

        return new Paginated($this->resource->rows(new Collection($page->data)), $page->meta, $page->links);
    }

    /** @return Builder<ConsentRecord> */
    private function query(Person $person): Builder
    {
        return ConsentRecord::query()->with('document')->where('person_id', $person->id);
    }

    /** @param list<ConsentRecord> $rows */
    private function logRead(Person $person, PersonBasis $basis, array $rows): void
    {
        if ($basis !== PersonBasis::Own) {
            $this->accessLog->log($person->id, $rows[0] ?? $person, PersonAccess::accessBasis($basis));
        }
    }
}
