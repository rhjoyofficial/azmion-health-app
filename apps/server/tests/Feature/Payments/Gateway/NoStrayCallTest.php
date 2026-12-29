<?php

declare(strict_types=1);

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;

// Nobody faked anything in this file: the whole folder of the payment tests is shut (tests/Pest.php), so no test can reach a bank.
it('lets no payment test call out of the house', function (string $host): void {
    expect(Http::preventingStrayRequests())->toBeTrue()->and(fn () => Http::get($host))->toThrow(StrayRequestException::class);
})->with(['https://sandbox.sslcommerz.com/validator/api/merchantTransIDvalidationAPI.php', 'https://securepay.sslcommerz.com/gwprocess/v4/api.php']);
