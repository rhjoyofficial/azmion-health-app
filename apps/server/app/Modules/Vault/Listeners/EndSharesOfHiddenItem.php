<?php

declare(strict_types=1);

namespace App\Modules\Vault\Listeners;

use App\Modules\Accounts\Events\ItemHidden;
use App\Modules\Accounts\Support\DoctorShares;
use App\Modules\Vault\Actions\Shares\PaperToShare;
use App\Modules\Vault\Support\VaultAddress;
use App\Modules\Vault\Support\VaultProblem;

/**
 * A paper hidden from everyone is shared with no doctor any more, and "Show again" does not bring a share back (plan-WP-18
 * decisions 20 and 43). HideItem announces the event inside its transaction, and this runs there and then: never queued, never
 * after the commit, and it catches nothing. So the paper is hidden and its shares are over, or neither.
 */
final class EndSharesOfHiddenItem
{
    public function __construct(private readonly DoctorShares $shares) {}

    public function handle(ItemHidden $event): void
    {
        if ($event->itemType !== 'vault_item') {
            return;
        }
        // First the row a share takes too, then the look for live shares: whichever comes second sees the other. An old page of a
        // deleted paper would leave a line under "Hidden" that leads nowhere.
        if (PaperToShare::lock($event->personId, $event->itemId) === 'deleted') {
            throw new VaultProblem('paper_gone', 404, backTo: VaultAddress::of($event->personId));
        }
        // Hidden from one adult: the doctors of the person are not that adult.
        if ($event->hiddenFromUserId !== null) {
            return;
        }
        $this->shares->endOfItem($event->personId, $event->itemId, 'item_hidden');
    }
}
