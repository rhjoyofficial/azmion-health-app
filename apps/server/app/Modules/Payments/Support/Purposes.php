<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;

/** Finds the module that sells what a basket is for. `wallet_topup` has none and never gets one: the wallet is not loaded (decision 28). */
final class Purposes
{
    public function __construct(private readonly Application $app) {}

    public function of(string $type): CheckoutPurpose
    {
        foreach ($this->app->tagged(CheckoutPurpose::TAG) as $purpose) {
            if ($purpose instanceof CheckoutPurpose && $purpose->type() === $type) {
                return $purpose;
            }
        }

        throw new InvalidArgumentException("nothing is sold under the purpose {$type}");
    }

    public static function isOrder(Checkout $basket): bool
    {
        return $basket->purpose_type === 'service_order';
    }

    public static function isChat(Checkout $basket): bool
    {
        return $basket->purpose_type === 'doctor_chat';
    }

    /** The booking that a basket has to do with; null: none. */
    public function bookingOf(Checkout $basket): ?string
    {
        $purpose = $this->of($basket->purpose_type);

        return $purpose instanceof FeeDifferencePurpose ? $purpose->bookingId($basket->purpose_id) : ($basket->purpose_type === 'booking' ? $basket->purpose_id : null);
    }

    /** Where this can be paid (again). Null: the difference of a pass is paid where the pass is offered. */
    public function payAddress(Checkout $basket): ?string
    {
        return match (true) {
            $basket->purpose_type === 'booking' => PayAddress::pay($basket->person_id, $basket->purpose_id),
            self::isOrder($basket) => PayAddress::order($basket->person_id, $basket->purpose_id),
            self::isChat($basket) => PayAddress::chat($basket->person_id, $basket->purpose_id),
            PatientDue::query()->whereKey($basket->purpose_id)->exists() => PayAddress::due($basket->purpose_id),
            default => null,
        };
    }
}
