<?php

declare(strict_types=1);

use App\Core\Http\PublicUrl;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Gateway\GatewayOff;
use App\Modules\Payments\Gateway\SslCommerzAccount;
use App\Modules\Payments\Gateway\SslCommerzGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\Support\PayFixtures as Pay;
use Tests\Support\SslCommerzFake as Bank;

uses(RefreshDatabase::class);

/*
 * The page of the bank is opened (plan-WP-13 decisions 2, 6 and 50): what leaves our house, over which line, and which answer is a page.
 */

beforeEach(function (): void {
    Pay::boot();
    $this->bank = Bank::boot();
    $this->order = new PaymentOrder('0194b3a0-0000-7000-8000-0000000000aa', 'PTESTNUMBER000000000000000001', 500, 'Rahima Khatun', '+8801712345678');
    $this->open = fn (?PaymentOrder $order = null) => app(SslCommerzAccount::class)->gateway()->open($order ?? $this->order);
    $this->why = function (?PaymentOrder $order = null): string {
        try {
            ($this->open)($order);
        } catch (GatewayFailed $e) {
            expect($e->getPrevious())->toBeNull();

            return $e->why;
        }

        return 'a page';
    };
});

it('WhatWeSend: exactly these fields and values, and no other', function (): void {
    config(['mail.from.address' => 'office@dorodi.test']);
    ($this->open)();
    $base = PublicUrl::base();

    expect($this->bank->calls)->toHaveCount(1)->and($this->bank->calls[0]['host'])->toBe(Bank::SANDBOX)->and($this->bank->calls[0]['method'])->toBe('POST')
        ->and($this->bank->calls[0]['fields'])->toBe([
            'total_amount' => '500.00', 'currency' => 'BDT', 'tran_id' => 'PTESTNUMBER000000000000000001',
            'success_url' => $base.'/payments/sslcommerz/return/success', 'fail_url' => $base.'/payments/sslcommerz/return/fail',
            'cancel_url' => $base.'/payments/sslcommerz/return/cancel', 'ipn_url' => $base.'/webhooks/sslcommerz/ipn',
            'emi_option' => '0', 'cus_name' => 'Rahima Khatun', 'cus_email' => 'office@dorodi.test', 'cus_add1' => 'Dhaka', 'cus_city' => 'Dhaka', 'cus_postcode' => '1000',
            'cus_country' => 'Bangladesh', 'cus_phone' => '+8801712345678', 'shipping_method' => 'NO', 'num_of_item' => '1', 'product_name' => 'Health service',
            'product_category' => 'Health service', 'product_profile' => 'non-physical-goods', 'store_id' => Bank::STORE, 'store_passwd' => Bank::PASSWORD,
        ]);
});

it('names addresses of ours that exist', function (): void {
    ($this->open)();
    foreach (['success_url', 'fail_url', 'cancel_url', 'ipn_url'] as $field) {
        $path = substr($this->bank->calls[0]['fields'][$field], strlen(PublicUrl::base()));
        $this->post($path)->assertStatus($field === 'ipn_url' ? 200 : 303);
    }
});

it('gives back the page and the key of its session', function (): void {
    $page = ($this->open)();
    expect([$page->sessionKey, $page->address])->toBe(['F298BC45B0688E02768900C4F6B28C8B', Bank::session()['GatewayPageURL']]);
});

it('cuts a long name, sends none of its control signs, and has a word for none', function (string $name, string $sent): void {
    ($this->open)(new PaymentOrder('id', 'P1', 10, $name, '+8801712345678'));
    expect($this->bank->calls[0]['fields']['cus_name'])->toBe($sent);
})->with([[str_repeat('রহিমা', 20), mb_substr(str_repeat('রহিমা', 20), 0, 50)], ["Rahima\r\nBcc: x", 'Rahima Bcc: x'], ['  ', 'Customer']]);

it('opens no page without a phone of the payer: the bank wants one, and nobody else is named', function (): void {
    expect(($this->why)(new PaymentOrder('id', 'P1', 500, 'Rahima', null)))->toBe('no phone of the payer')->and($this->bank->calls)->toBe([]);
});

it('takes no page but one of the bank itself', function (mixed $address): void {
    $this->bank->page = [...Bank::session(), 'GatewayPageURL' => $address];
    expect(($this->why)())->toBe('a page that is not its own');
})->with([
    'another house' => ['https://evil.test/gwprocess/v4/gw.php'], 'the beginning is right' => ['https://sandbox.sslcommerz.com.evil.test/x'], 'a login in it' => ['https://sandbox.sslcommerz.com@evil.test/x'],
    'no lock' => ['http://sandbox.sslcommerz.com/x'], 'another door' => ['https://sandbox.sslcommerz.com:8443/x'], 'a script' => ['javascript:alert(1)'], 'no house' => ['//sandbox.sslcommerz.com/x'],
    'the live one while we test' => [Bank::LIVE.'/x'], 'a line end' => [Bank::SANDBOX."/x\r\nSet-Cookie: a=b"], 'a line end at the end' => [Bank::SANDBOX."/x\n"],
    'a wrong slash' => ['https://sandbox.sslcommerz.com\\@evil.test/x'], 'nothing' => [''], 'null' => [null], 'a list' => [['x']], 'far too long' => [Bank::SANDBOX.'/'.str_repeat('a', 2100)],
]);

it('takes no answer that is no page', function (array $but, string $why): void {
    $this->bank->page = [...Bank::session(), ...$but];
    expect(($this->why)())->toBe($why);
})->with([[['status' => 'FAILED', 'failedreason' => 'Store Credential Error'], 'the page was refused'], [['status' => null], 'the page was refused'],
    [['sessionkey' => ''], 'a page without a session'], [['sessionkey' => 'a b'], 'a page without a session'], [['sessionkey' => str_repeat('A', 51)], 'a page without a session']]);

it('is no page when the bank is silent, broken, or sends us on', function (): void {
    foreach ([[500, 'x', 'an answer 500'], [302, '', 'an answer 302'], [200, 'oops', 'an answer that is no JSON']] as [$status, $body, $why]) {
        $this->bank->raw['page'] = [$status, $body, ['Location' => 'https://elsewhere.test/']];
        expect(($this->why)())->toBe($why);
    }
    $this->bank->silent = ['page'];
    expect(($this->why)())->toBe('no answer');
});

it('GatewayLine: checks the certificate, takes no old line, follows nobody and waits 15 seconds at most', function (): void {
    $options = (new ReflectionClass(SslCommerzGateway::class))->getMethod('line')->invoke(app(SslCommerzAccount::class)->gateway())->getOptions();
    expect($options['verify'])->toBeTrue()->and($options['crypto_method'])->toBe(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT)->and($options['allow_redirects'])->toBeFalse()
        ->and($options['timeout'])->toBe(15)->and($options['connect_timeout'])->toBe(5);
});

it('has nobody who listens to outgoing calls: their addresses hold the password of the store', function (): void {
    foreach ([RequestSending::class, ResponseReceived::class, ConnectionFailed::class] as $event) {
        expect(Event::hasListeners($event))->toBeFalse($event);
    }
});

describe('which host', function (): void {
    it('is the test bank outside of the website and in sample mode, the real one only on the website without it, and none for every other mix', function (string $environment, bool $isSample, ?string $host): void {
        app()->detectEnvironment(fn (): string => $environment);
        // Whoever writes an address into the configuration changes nothing: the two stand in the code.
        config(['app.url' => 'https://dorodi.test', 'payments.sslcommerz.host' => 'https://evil.test', 'payments.sslcommerz.url' => 'https://evil.test']);
        if (! $isSample) {
            Pay::sampleModeOff();
        }
        $gateway = app(SslCommerzAccount::class)->gateway();
        if ($host === null) {
            expect($gateway)->toBeNull()->and(app(GatewayBinding::class)->for('sslcommerz'))->toBeInstanceOf(GatewayOff::class)->and(app(GatewayBinding::class)->current())->toBeNull();

            return;
        }
        $this->bank->page = Bank::session($host);
        $gateway->open($this->order);
        expect($this->bank->calls[0]['host'])->toBe($host)->and(app(GatewayBinding::class)->for('sslcommerz'))->toBeInstanceOf(SslCommerzGateway::class)
            ->and(app(GatewayBinding::class)->current())->toBeInstanceOf(SslCommerzGateway::class);
    })->with([
        'a developer' => ['local', true, Bank::SANDBOX], 'a test' => ['testing', true, Bank::SANDBOX], 'a test website' => ['staging', true, Bank::SANDBOX],
        'the website' => ['production', false, Bank::LIVE], 'the website with sample doctors' => ['production', true, null],
        'a developer without sample mode' => ['local', false, null], 'a test website without it' => ['staging', false, null], 'a word nobody knows' => ['Production', false, null],
    ]);

    it('is none without the two words of the store: nothing breaks, and it is said once', function (mixed $id, mixed $password): void {
        config(['payments.sslcommerz' => ['store_id' => $id, 'store_password' => $password]]);
        Log::spy();
        foreach ([1, 2, 3] as $ignored) {
            expect(app(SslCommerzAccount::class)->gateway())->toBeNull()->and(app(GatewayBinding::class)->current())->toBeNull()
                ->and(app(GatewayBinding::class)->for('sslcommerz'))->toBeInstanceOf(GatewayOff::class);
        }
        Log::shouldHaveReceived('error')->once();
    })->with([[null, null], ['', ''], [Bank::STORE, null], [Bank::STORE, ''], [null, 'x'], [' ', 'x'], [['a'], 'x']]);

    it('has a word for what is missing, for the page of the office, without a store or an address', function (string $environment, bool $isSample, ?string $store, ?string $word): void {
        app()->detectEnvironment(fn (): string => $environment);
        config(['payments.sslcommerz.store_id' => $store]);
        if (! $isSample) {
            Pay::sampleModeOff();
        }
        expect(app(SslCommerzAccount::class)->shutBecause())->toBe($word);
    })->with([
        ['testing', true, Bank::STORE, null], ['production', false, Bank::STORE, null], ['testing', true, null, 'no_store'],
        ['production', true, Bank::STORE, 'sample_mode_on_the_website'], ['staging', false, Bank::STORE, 'sample_mode_off_outside_the_website'],
    ]);

    it('says nothing about an empty account where another bank is chosen', function (): void {
        config(['payments.gateway' => 'practice', 'payments.sslcommerz' => ['store_id' => null, 'store_password' => null]]);
        Log::spy();
        expect(app(GatewayBinding::class)->for('sslcommerz'))->toBeInstanceOf(GatewayOff::class);
        Log::shouldNotHaveReceived('error');
    });

    it('says its name, its smallest sum and its account', function (): void {
        $gateway = app(SslCommerzAccount::class)->gateway();
        expect([$gateway->name(), $gateway->minimumTaka(), $gateway->clearingAccount()])->toBe(['sslcommerz', 10, '1100-gateway-clearing']);
    });
});
