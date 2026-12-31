<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\SwitchedOff;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Vault\Actions\Shares\PaperToShare;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The notices about shared papers (VaultNotices): may this login still read one (plan-WP-15 decision 16)?
 *
 * - `vault.share.received`, to the doctor: while there is a paper of this person that they can open by a share, as ListSharedWithDoctor
 *   asks it. A share that ended, was stopped or whose papers were hidden from the doctor is over.
 * - `vault.share.started`, to those who answer for the person: the person and a manager of the family. Not a caregiver, whatever they
 *   may see otherwise. `vault.report_withdrawn` goes to the same people.
 */
final class NoticedShares
{
    public function __construct(private readonly PersonAccess $people, private readonly DoctorShares $shares) {}

    /**
     * @param  list<string>  $personIds
     * @return list<string> the persons whose papers this doctor can still open
     */
    public function received(User $reader, array $personIds): array
    {
        if ($personIds === [] || ApprovedDoctor::idOf($reader) === null) {
            return [];
        }

        return array_values(DB::table('vault_items')->join('persons as p', 'p.id', '=', 'vault_items.person_id')
            ->whereIn('vault_items.person_id', $personIds)->where('vault_items.status', 'active')
            ->whereRaw(SwitchedOff::openSql('p'))
            ->whereRaw(DoctorShares::liveSql('vault_items.person_id', 'vault_items.id'), $this->shares->liveValues($reader))
            ->whereNotExists(fn (Builder $rule) => PaperToShare::hiding($rule)
                ->where(fn (Builder $whom) => $whom->whereNull('hiding.hidden_from_user_id')->orWhere('hiding.hidden_from_user_id', $reader->id)))
            ->distinct()->pluck('vault_items.person_id')->map(strval(...))->all());
    }

    /** `vault.report_withdrawn.doctor`: it names nobody, and leads to the own list of this doctor. */
    public function mayRead(User $reader): bool
    {
        return ApprovedDoctor::idOf($reader) !== null;
    }

    public function started(User $reader, string $personId): bool
    {
        return in_array($this->people->anyBasis($reader, $personId), [PersonBasis::Own, PersonBasis::FamilyManager], true);
    }
}
