<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateway;

/** The two addresses of SSLCommerz (its page, read on 28 Dec 2026). They stand in the code: no setting and no variable can name a third. */
enum SslCommerzHost: string
{
    case Sandbox = 'https://sandbox.sslcommerz.com';

    case Live = 'https://securepay.sslcommerz.com';

    /** May the browser of a payer be sent there? Only to this very host, over https, without a login or a port, and with no sign that a browser reads in its own way. */
    public function owns(string $address): bool
    {
        return strlen($address) <= 2048 && str_starts_with($address, $this->value.'/') && preg_match('/\A[\x21-\x5B\x5D-\x7E]+\z/D', $address) === 1;
    }
}
