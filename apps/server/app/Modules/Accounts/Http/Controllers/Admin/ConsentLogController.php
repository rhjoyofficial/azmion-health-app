<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Admin;

use App\Core\Auth\Contracts\AccountDisplayName;
use App\Core\Crypto\BlindIndex;
use App\Core\Database\Casts\Bytea;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Core\Http\PublicUrl;
use App\Core\Time\DhakaTime;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Accounts\Http\Requests\ConsentLogSearchRequest;
use App\Modules\Accounts\Models\ConsentDocument;
use App\Modules\Accounts\Models\ConsentRecord;
use App\Modules\Accounts\Models\Person;
use App\Modules\Accounts\Support\ConsentAnswers;
use App\Modules\Accounts\Support\ConsentLogReader;
use App\Modules\Accounts\Support\StaffLookup;
use App\Modules\Accounts\Support\StaffLookupPage;
use App\Modules\Accounts\Support\StaffLookups;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * AD-57, the consent log (plan-WP-08 decision 28; props: types/admin-pages.d.ts ConsentLogPageProps). The routes carry
 * `accounts.consent_log.read` on the admin surface, and Support\ConsentLogReader lets in only those who may read
 * OTHER people's consents: an admin, and operations with a written reason. Until there is a search with its reason the
 * page shows neither a person nor a row: one gate for both, so a phone never turns into a name unwritten.
 *
 * The search is a POST with an exact phone (patient accounts only, in one query) or a person id. Support\StaffLookups
 * writes the audit row with the reason and the access row, counts it with AD-09, and keeps it under a short-lived id of
 * this session; the answer is a 303 to that id, found or not. No phone and no reason in a URL; the key and the dates are
 * the query of the result page, which is read again on every GET.
 */
final class ConsentLogController
{
    private const string FORM = '/admin/consent-log';

    public function __construct(private readonly StaffLookups $lookups, private readonly ConsentLogReader $reader, private readonly ConsentAnswers $answers) {}

    public function index(Request $request): Response
    {
        return $this->page($request, null, null);
    }

    public function search(ConsentLogSearchRequest $request): RedirectResponse
    {
        $phone = $request->phone();
        // One query with the kind in it: another kind of account is never found first and dropped after.
        $account = $phone === null ? null
            : User::query()->where('phone_hash', Bytea::literal(BlindIndex::of(BlindIndex::PHONE, $phone)))->where('account_kind', 'patient')->first();
        $person = $phone === null
            ? Person::query()->find($request->personId())
            : Person::query()->where('user_id', $account->id ?? '00000000-0000-0000-0000-000000000000')->first();
        // An account without a profile has no consent to show: it answers like nobody.
        $id = $this->lookups->open($request, StaffLookupPage::ConsentLog, $person === null ? null : $account, $person, $request->reason());

        $answer = redirect()->to(PublicUrl::to(self::FORM.'/searches/'.$id), 303);

        return $person === null ? $answer->withErrors(['search' => Words::get('accounts.consent_log.no_match')]) : $answer;
    }

    public function show(Request $request, string $search): Response|RedirectResponse
    {
        $needsReason = $this->reader->needsReason(self::staff($request));
        $found = $this->lookups->find($request, StaffLookupPage::ConsentLog, $search);
        // A search written without a reason (an admin's) opens nothing any more for somebody who needs one now.
        if ($found === null || ($needsReason && $found->reason === null)) {
            return redirect()->to(PublicUrl::to(self::FORM), 303);
        }

        return $this->page($request, $found, $found->personId === null ? null : Person::query()->find($found->personId));
    }

    private function page(Request $request, ?StaffLookup $lookup, ?Person $person): Response
    {
        return Inertia::render('admin/consent-log', [
            'filters' => [
                'personId' => $person?->id,
                'key' => self::filter($request, 'key'),
                'from' => self::filter($request, 'from'),
                'to' => self::filter($request, 'to'),
            ],
            // A small fixed set: the choices of the key filter, which matches a whole key. The texts for doctors are in no
            // record of a person (doctor_consent_records), so they are no choice here.
            'textKeys' => ConsentDocument::query()->where('audience', 'patient')->distinct()->orderBy('key')->pluck('key')->all(),
            'needsReason' => $this->reader->needsReason(self::staff($request)),
            'person' => $lookup === null || $person === null ? null : ['personId' => $person->id, 'name' => (string) $person->display_name],
            'records' => $lookup === null || $person === null ? null : $this->records($request, $person),
            'actions' => ['search' => PublicUrl::to(self::FORM.'/search')],
        ]);
    }

    /** @return Paginated<array<string, mixed>> rows of ConsentLogRow, newest first */
    private function records(Request $request, Person $person): Paginated
    {
        $page = ListQuery::from($request)->defaultSort('-recorded_at')->filters([
            'key' => fn (Builder $query, string $key): Builder => $query->whereHas('document', fn (Builder $documents) => $documents->where('key', $key)),
            'from' => fn (Builder $query, string $day): Builder => $query->where('recorded_at', '>=', self::day('from', $day, DhakaTime::dayStart(...))),
            'to' => fn (Builder $query, string $day): Builder => $query->where('recorded_at', '<', self::day('to', $day, DhakaTime::dayEnd(...))),
        ])->pages(ConsentRecord::query()->with('document')->where('person_id', $person->id));

        $givers = User::query()->whereIn('id', array_unique(array_map(fn (ConsentRecord $row): string => (string) $row->given_by_user_id, $page->data)))->get()->keyBy('id');
        $profiles = Person::query()->whereIn('user_id', $givers->keys()->all())->pluck('display_name', 'user_id');
        $names = app(AccountDisplayName::class);
        $notGiven = $this->answers->notGiven(array_map(fn (ConsentRecord $row): string => (string) $row->id, $page->data));

        // A template type is not widened on return: state the element type.
        /** @var Paginated<array<string, mixed>> $rows */
        $rows = new Paginated(array_map(function (ConsentRecord $row) use ($givers, $profiles, $names, $notGiven): array {
            $giver = $givers->get($row->given_by_user_id);
            $name = trim((string) $profiles->get($row->given_by_user_id));

            return [
                'id' => $row->id,
                'documentKey' => (string) $row->document?->key,
                'version' => (int) $row->document?->version,
                'locale' => (string) $row->document?->locale,
                'purpose' => $row->purpose,
                'action' => isset($notGiven[$row->id]) ? 'not_given' : $row->action,
                'method' => $row->method,
                'context' => $row->context,
                'givenByName' => $name !== '' ? $name : ($giver === null ? '' : $names->for($giver)),
                'recordedAt' => DhakaTime::toDhaka($row->recorded_at)->toIso8601String(),
            ];
        }, $page->data), $page->meta, $page->links);

        return $rows;
    }

    /** @param  callable(string): CarbonImmutable  $edge */
    private static function day(string $filter, string $day, callable $edge): string
    {
        try {
            return $edge($day)->format('Y-m-d H:i:s.uP');
        } catch (InvalidArgumentException) {
            throw InvalidListQuery::field("filter.{$filter}", 'Send the day as YYYY-MM-DD.');
        }
    }

    private static function filter(Request $request, string $name): ?string
    {
        $value = $request->input("filter.{$name}");

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function staff(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
