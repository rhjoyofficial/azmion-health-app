<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Shares;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Support\DoctorShare;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Vault\Support\VaultNotices;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Gives a live share a later end (plan-WP-18 decision 41): the old grant is stopped and a new one given, in one transaction and on
 * one moment. The share gets a new id; the person sees one share from its first day on.
 */
final class ExtendShare
{
    public function __construct(
        private readonly ShareGuard $guard,
        private readonly SettingsService $settings,
        private readonly VaultNotices $notices,
    ) {}

    /** The share as it is now, under its new id. */
    public function handle(User $actor, string $personId, string $shareId, ShareEnd $end): DoctorShare
    {
        $this->guard->authorize($actor, $personId);
        $this->guard->notInCooloff($actor);

        return DB::transaction(function () use ($actor, $personId, $shareId, $end): DoctorShare {
            $this->guard->hold($actor, $personId);
            // The share is read after the lock of the person, and again on the moment, after the lock of the paper.
            $asked = self::find(app(DoctorShares::class), $personId, $shareId);
            $itemId = (string) $asked->itemId;
            PaperToShare::hold($personId, $itemId);

            $moment = ShareMoment::take();
            $share = self::find($moment->shares, $personId, $shareId);
            $doctor = $this->guard->doctor($actor, $share->doctorId);
            $until = $end->from($moment->now, $this->settings);
            if ($until->lessThanOrEqualTo($share->endsAt)) {
                throw new VaultProblem('share_end_not_later', field: 'ends_at');
            }
            $moment->give($actor, $personId, $doctor->id, $itemId, $until, $share);
            $this->notices->shareReceived($doctor->id, $personId);
            $this->notices->shareStarted($personId);

            return $moment->liveOf($personId, $doctor->id, $itemId) ?? throw new LogicException('an extended share is live');
        }, 2);
    }

    /** @throws VaultProblem share_ended @throws NotFoundHttpException not a share of one paper of this person */
    private static function find(DoctorShares $shares, string $personId, string $shareId): DoctorShare
    {
        $isAsked = fn (DoctorShare $share): bool => $share->id === strtolower($shareId) && $share->scope === Scope::VaultItem->value;
        $live = array_find($shares->live($personId), $isAsked);
        if ($live !== null) {
            return $live;
        }

        throw array_any($shares->ended($personId), $isAsked) ? new VaultProblem('share_ended', 409) : new NotFoundHttpException;
    }
}
