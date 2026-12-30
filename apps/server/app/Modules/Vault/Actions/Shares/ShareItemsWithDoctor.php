<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Vault\Support\SharedPapers;
use App\Modules\Vault\Support\VaultNotices;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\DB;

/**
 * Shares chosen papers with one doctor until an end (plan-WP-18 decisions 39 and 41): one grant for each paper, all or none. No
 * PIN (CR-29); the own side is told instead. A paper this doctor already holds for longer keeps the share it has.
 */
final class ShareItemsWithDoctor
{
    public function __construct(
        private readonly ShareGuard $guard,
        private readonly SettingsService $settings,
        private readonly VaultNotices $notices,
    ) {}

    /**
     * @param  list<string>  $itemIds
     * @param  bool  $tellDoctor  false: the caller tells the doctor more than "papers were shared"
     */
    public function handle(User $actor, string $personId, array $itemIds, string $doctorId, ShareEnd $end, bool $tellDoctor = true): SharedPapers
    {
        $this->guard->authorize($actor, $personId);
        $this->guard->notInCooloff($actor);
        $ids = array_values(array_unique(array_map(strtolower(...), $itemIds)));
        $max = $this->settings->int('vault.share_max_items');
        if ($ids === [] || count($ids) > $max) {
            throw new VaultProblem($ids === [] ? 'item_gone' : 'too_many_items', field: 'item_ids', values: $ids === [] ? [] : ['max' => $max]);
        }
        sort($ids); // the lock order

        return DB::transaction(function () use ($actor, $personId, $ids, $doctorId, $end, $tellDoctor): SharedPapers {
            $this->guard->hold($actor, $personId);
            $doctor = $this->guard->doctor($actor, $doctorId, 'doctor_id');
            foreach ($ids as $itemId) {
                PaperToShare::hold($personId, $itemId, 'item_ids');
            }

            $moment = ShareMoment::take();
            $until = $end->from($moment->now, $this->settings);
            $given = false;
            foreach ($ids as $itemId) {
                $live = $moment->liveOf($personId, $doctor->id, $itemId);
                if ($live === null || $live->endsAt->lessThan($until)) {
                    $moment->give($actor, $personId, $doctor->id, $itemId, $until, $live);
                    $given = true;
                }
            }
            if ($given) {
                if ($tellDoctor) {
                    $this->notices->shareReceived($doctor->id, $personId);
                }
                $this->notices->shareStarted($personId);
            }

            return new SharedPapers(array_values(array_filter($moment->shares->live($personId),
                fn (DoctorShare $share): bool => $share->doctorId === $doctor->id && in_array($share->itemId, $ids, true))), $until);
        }, 2);
    }
}
