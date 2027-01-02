<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Finance;

use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Models\User;
use App\Modules\Accounts\Support\PatientDisplayNames;
use App\Modules\Payments\Actions\Dues\WaiveDue;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\OwnSide;
use App\Modules\Payments\Support\SeesPayers;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/** What patients owe after a pass to a dearer doctor: the open ones, or those that ended. By cursor, newest first. */
final readonly class ListDues
{
    private const array STATES = ['open', 'paid', 'waived'];

    public function __construct(private PatientDisplayNames $names, private OwnSide $ownSide, private TwoPeople $people, private SeesPayers $seesPayers) {}

    /**
     * @return array<string, mixed> FinanceDuesPage
     *
     * @throws InvalidListQuery 422
     */
    public function handle(User $viewer, Request $request): array
    {
        $given = $request->query('filter');
        $query = PatientDue::query();
        if (! is_array($given) || ! isset($given['status'])) {
            $query->where('status', 'open');
        }
        $page = ListQuery::from($request)->filters([
            'status' => static fn (Builder $rows, string $status) => $rows->where('status', in_array($status, self::STATES, true) ? $status : throw InvalidListQuery::filter('status', 'Not a state of a due.')),
        ])->defaultSort('-created_at')->cursor($query);

        return ['dues' => ['data' => $this->rows($viewer, new Collection($page->data)), 'meta' => $page->meta], 'aloneUpToTaka' => $this->people->threshold()];
    }

    /**
     * @param  Collection<int, PatientDue>  $dues
     * @return list<array<string, mixed>> of FinanceDueRow
     */
    private function rows(User $viewer, Collection $dues): array
    {
        $seesPayer = $this->seesPayers->of($viewer);
        $names = $seesPayer ? $this->names->namesFor(array_values($dues->pluck('payer_user_id')->unique()->all())) : [];
        $asked = MoneyApproval::query()->where('kind', WaiveDue::KIND)->where('status', 'pending')->whereIn('subject_id', $dues->pluck('id'))->pluck('subject_id');
        $own = $this->ownSide->of($viewer, $dues->map(static fn (PatientDue $due): array => [$due->payer_user_id, $due->person_id])->all());
        $may = Gate::forUser($viewer)->allows(MoneyRights::OF_KIND[WaiveDue::KIND]);

        return array_values($dues->map(static function (PatientDue $due) use ($seesPayer, $names, $asked, $own, $may): array {
            $isAsked = $asked->contains($due->id);
            $isOwn = $own[OwnSide::key($due->payer_user_id, $due->person_id)];
            $isOpen = $due->status === 'open';

            return ['id' => $due->id, 'status' => $due->status, 'taka' => $isOpen ? $due->owed_taka : $due->amount_taka - $due->netted_taka, 'nettedTaka' => $due->netted_taka,
                ...($seesPayer ? ['payerName' => $names[$due->payer_user_id] ?? null] : []), 'at' => $due->created_at->toIso8601ZuluString(), 'isAtBank' => $due->in_checkout_id !== null, 'isAsked' => $isAsked,
                'waiveUrl' => $may && ! $isOwn && ! $isAsked && $isOpen && $due->in_checkout_id === null ? MoneyAddress::waiveDue($due->id) : null,
                'whyNot' => $seesPayer && $isOpen && $isOwn ? 'own_side' : null];
        })->all());
    }
}
