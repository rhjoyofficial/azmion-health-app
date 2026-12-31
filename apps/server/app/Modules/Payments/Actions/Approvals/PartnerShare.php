<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Approvals;

use App\Models\User;
use App\Modules\Payments\Contracts\PartnerShares;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Our share of the orders of one partner changes when two people agree (plan-WP-22 decision 20). The money goes to a partner and not to a
 * login, so the question about the own side is asked for every login that works or worked there. An order that is paid keeps its share.
 */
final readonly class PartnerShare
{
    /** `money_approvals.kind`; the trigger `partners_share_guard` looks for an answer of this kind. */
    public const string KIND = 'partner_share';

    public function __construct(private PartnerShares $shares, private TwoPeople $people) {}

    /**
     * @param  int|null  $shareBp  in hundredths of a percent; null: the share that holds for all
     * @param  string  $note  why, 10 letters or more
     *
     * @throws PaymentProblem partner_share_same, own_money, waits_already (409)
     * @throws AuthorizationException
     */
    public function ask(User $by, string $partnerId, ?int $shareBp, string $note): MoneyApproval
    {
        return DB::transaction(function () use ($by, $partnerId, $shareBp, $note): MoneyApproval {
            $now = $this->shares->hold($partnerId) ?? throw new NotFoundHttpException;
            if ($now['shareBp'] === $shareBp) {
                throw new PaymentProblem('partner_share_same', field: 'share');
            }
            $this->assertApart($by, $partnerId);

            // No sum: how much it will be hangs on the orders to come.
            return $this->people->ask(self::KIND, $partnerId, 0, $by, $note, payload: ['bp' => $shareBp, 'from' => $now['shareBp']]);
        }, 3);
    }

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            $partnerId = $asked->subject_id;
            $now = $this->shares->hold($partnerId) ?? throw new PaymentProblem('nothing_waits');
            $this->assertApart($by, $partnerId);
            $row = $this->people->decide($asked->id, $by, $agrees);
            if (! $agrees) {
                return;
            }
            $this->assertApart(User::query()->find($row->requested_by) ?? throw new PaymentProblem('asker_may_not'), $partnerId);
            // The question was about the share of then.
            if (($row->payload['from'] ?? null) !== $now['shareBp']) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->shares->put($partnerId, $row->payload['bp'] ?? null);
        }, 3);
    }

    /**
     * May this colleague neither ask nor answer about these partners?
     *
     * @param  list<string>  $partnerIds
     * @return array<string, bool> by partner
     */
    public function ownSide(User $colleague, array $partnerIds): array
    {
        $logins = $this->shares->loginsOf($partnerIds);
        $own = [];
        foreach ($partnerIds as $partnerId) {
            $own[$partnerId] = collect($logins[$partnerId] ?? [])->contains(fn (string $login): bool => $this->people->isOwn($colleague, $login));
        }

        return $own;
    }

    /** @throws PaymentProblem own_money (409) */
    private function assertApart(User $colleague, string $partnerId): void
    {
        foreach ($this->shares->loginsOf([$partnerId])[$partnerId] ?? [] as $login) {
            $this->people->assertNotOwn($colleague, $login);
        }
    }
}
