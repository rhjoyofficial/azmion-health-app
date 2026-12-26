<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AccessLogger;
use App\Core\Http\ListQuery;
use App\Core\Http\Paginated;
use App\Models\User;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Vault\Models\VaultItem;
use App\Modules\Vault\Support\ApprovedDoctor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Shared with me" of a doctor (plan-WP-18 decision 42): the patients, the papers of one patient, one paper. The lists ask in SQL
 * what VaultItemPolicy::viewAsDoctor asks for one paper: the share itself with the person and the doctor behind it
 * (DoctorShares::liveSql), the paper still there, and not hidden from this doctor. Everything is asked anew on each request.
 */
final class ListSharedWithDoctor
{
    public function __construct(
        private readonly DoctorShares $shares,
        private readonly AccessLogger $log,
    ) {}

    /** Whether this doctor may read shared papers now. The console page asks, to say why it has no rows; every read here refuses for itself. */
    public function mayRead(User $doctor): bool
    {
        return ApprovedDoctor::idOf($doctor) !== null;
    }

    /**
     * The patients with a live share, the soonest end first. A row is a VaultItem in name only: `id` is the person's, with `name`,
     * `item_count` and `ends_at` (the last end of these shares), so that ListQuery can page it.
     *
     * @return Paginated<VaultItem>
     */
    public function people(User $doctor, ListQuery $list): Paginated
    {
        $this->approved($doctor);
        $values = $this->shares->liveValues($doctor);
        $people = DB::table('vault_items')->join('persons as p', 'p.id', '=', 'vault_items.person_id')
            ->selectRaw('p.id, p.display_name AS name, count(*) AS item_count, max('.DoctorShares::liveUntilSql('vault_items.person_id', 'vault_items.id').') AS ends_at', $values)
            ->where('vault_items.status', 'active')
            ->whereRaw(SwitchedOff::openSql('p'))
            ->whereRaw(DoctorShares::liveSql('vault_items.person_id', 'vault_items.id'), $values)
            ->whereNotExists(fn (QueryBuilder $rule) => PaperToShare::hiding($rule)
                ->where(fn (QueryBuilder $whom) => $whom->whereNull('hiding.hidden_from_user_id')->orWhere('hiding.hidden_from_user_id', $doctor->id)))
            ->groupBy('p.id', 'p.display_name');

        return $list->defaultSort('ends_at')->cursor(VaultItem::query()->fromSub($people, 'vault_items'));
    }

    /**
     * The papers of one patient this doctor can open now, the newest first, each with `pages_count`; 404 when there is none.
     *
     * @return array{name: string, items: Paginated<VaultItem>}
     */
    public function papers(User $doctor, string $personId, ListQuery $list): array
    {
        $this->approved($doctor);
        /** @var Builder<VaultItem> $papers */
        $papers = VaultItem::query()->withCount('pages')->where('vault_items.status', 'active')
            ->whereRaw(DoctorShares::liveSql('vault_items.person_id', 'vault_items.id'), $this->shares->liveValues($doctor))
            ->withoutHiddenFor($doctor, $personId);
        $name = self::nameOf($personId);
        if (! (clone $papers)->exists()) {
            throw new NotFoundHttpException;
        }
        $this->shares->logListRead($personId, AccessBasis::Share);

        return ['name' => $name, 'items' => $list->defaultSort('-occurred_on')->cursor($papers)];
    }

    /**
     * One paper with the end of its share, or 404. The policy also says yes for a consult or an emergency (WP-16, WP-19); this
     * door is the share alone.
     *
     * @return array{name: string, item: VaultItem, endsAt: CarbonImmutable}
     */
    public function paper(User $doctor, string $personId, string $itemId): array
    {
        $values = $this->shares->liveValues($doctor);
        $item = VaultItem::query()->whereKey($itemId)->where('vault_items.person_id', $personId)
            ->select('vault_items.*')->selectRaw(DoctorShares::liveUntilSql('vault_items.person_id', 'vault_items.id').' AS share_ends_at', $values)
            ->whereRaw(DoctorShares::liveSql('vault_items.person_id', 'vault_items.id'), $values)
            ->first() ?? throw new NotFoundHttpException;
        Gate::forUser($doctor)->authorize('viewAsDoctor', $item);
        $name = self::nameOf($personId);
        $this->log->log($personId, $item, AccessBasis::Share);

        return ['name' => $name, 'item' => $item, 'endsAt' => CarbonImmutable::parse((string) $item->getAttribute('share_ends_at'))];
    }

    private function approved(User $doctor): void
    {
        if (! $this->mayRead($doctor)) {
            throw new NotFoundHttpException;
        }
    }

    private static function nameOf(string $personId): string
    {
        $name = DB::table('persons as p')->where('p.id', $personId)->whereRaw(SwitchedOff::openSql('p'))->value('p.display_name');

        return is_string($name) ? $name : throw new NotFoundHttpException;
    }
}
