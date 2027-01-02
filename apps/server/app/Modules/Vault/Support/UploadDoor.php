<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use App\Models\User;
use App\Modules\Vault\Contracts\PartnerOrderRight;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who may upload, for the two kinds of upload that share one path (type, size, drawn again, sealed): the side of the person, by the right
 * on the record, and a lab, by one order (plan-WP-22 decision 15). The order stands in the upload, so neither can go on with the other's.
 */
final class UploadDoor
{
    public function __construct(private readonly VaultAccess $access, private readonly PartnerOrderRight $orders) {}

    /** The first look, before a picture is drawn: it holds nothing. The write asks authorize(). @param string|null $orderId null: the side of the person */
    public function look(User $actor, string $personId, ?string $orderId): void
    {
        if ($orderId === null) {
            $this->access->authorize($actor, $personId, VaultRight::Upload);
        } elseif ($this->orders->mayAdd($actor, $orderId)?->personId !== $personId) {
            throw new NotFoundHttpException;
        }
    }

    /** In the transaction that writes, under the lock of the person. Every no is a 404. @param string|null $orderId null: the side of the person */
    public function authorize(User $actor, string $personId, ?string $orderId): void
    {
        if ($orderId === null) {
            $this->access->authorize($actor, $personId, VaultRight::Upload);
        } elseif ($this->orders->toAdd($actor, $orderId)?->personId !== $personId) {
            throw new NotFoundHttpException;
        }
    }
}
