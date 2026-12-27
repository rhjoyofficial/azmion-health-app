<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use InvalidArgumentException;

/** The doctor's part of one consult, as the books know it (plan-WP-13 decisions 17 to 19). */
final readonly class ConsultShare
{
    /**
     * @param  bool  $passThrough  the money model of the basket: our part is a service charge (`4100`), else consult revenue (`4110`)
     * @param  bool  $released  the share is ready already (`2110`), so what is taken back comes from there
     */
    public function __construct(public ?string $doctorId, public int $taka, public bool $passThrough = false, public bool $released = false)
    {
        if ($taka < 0 || ($doctorId === null && $taka > 0)) {
            throw new InvalidArgumentException('a share is not negative and belongs to a doctor');
        }
    }

    /** Nobody has a share: a doctor on duty is paid by the hour (decision 19). */
    public static function none(): self
    {
        return new self(null, 0);
    }

    public function ourAccount(): string
    {
        return $this->passThrough ? Postings::OUR_CHARGE : Postings::OUR_REVENUE;
    }
}
