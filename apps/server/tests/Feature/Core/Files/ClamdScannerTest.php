<?php

declare(strict_types=1);

use App\Core\Files\Scan\Scanner;
use App\Core\Files\Scan\ScannerUnavailable;
use App\Core\Files\Scan\ScanState;
use Carbon\CarbonImmutable;
use Tests\Support\FakeClamd;
use Tests\Support\UploadPictures;

/* The client of clamd against a small program that speaks its protocol. Whatever is not a plain yes is never a yes. */

afterEach(fn () => isset($this->clamd) ? $this->clamd->stop() : null);

it('reads the version and the date of the signatures', function (): void {
    $this->clamd = FakeClamd::start(CarbonImmutable::parse('2027-01-02 08:24:37'));
    $signatures = app(Scanner::class)->signatures();

    expect($signatures->version)->toBe('1.5.5/27885')->and($signatures->madeAt->toIso8601ZuluString())->toBe('2027-01-02T08:24:37Z');
});

it('has no signatures: then it is not there', function (): void {
    $this->clamd = FakeClamd::start(null);
    app(Scanner::class)->signatures();
})->throws(ScannerUnavailable::class);

it('sends a large file in pieces, the last one too', function (): void {
    $this->clamd = FakeClamd::start(CarbonImmutable::parse('2027-01-02 08:24:37'));
    $pieces = [...array_fill(0, 40, random_bytes(65536)), '', UploadPictures::eicar()];
    $bad = app(Scanner::class)->scan($pieces);
    $good = app(Scanner::class)->scan(array_slice($pieces, 0, 41));

    expect([$bad->isClean, $bad->found])->toBe([false, 'Eicar-Signature'])->and([$good->isClean, $good->found])->toBe([true, null]);
});

it('takes no other answer for a yes', function (string $way): void {
    $this->clamd = FakeClamd::start(CarbonImmutable::parse('2027-01-02 08:24:37'), $way);
    $began = microtime(true);

    expect(fn () => app(Scanner::class)->scan(['a file']))->toThrow(ScannerUnavailable::class)
        ->and(microtime(true) - $began)->toBeLessThan(6.0);
})->with(['error', 'toolarge', 'silent', 'cut', 'garbage']);

it('does not call a file clean, nor bad, that the scanner did not read to the end', function (): void {
    $this->clamd = FakeClamd::start(CarbonImmutable::parse('2027-01-02 08:24:37'));
    $deep = 'harmless';
    foreach (range(1, 13) as $ignored) {
        $deep = (string) gzencode($deep);
    }
    $verdict = app(Scanner::class)->scan([$deep]);

    expect($verdict->state)->toBe(ScanState::Unchecked)->and($verdict->isClean)->toBeFalse()
        ->and($verdict->found)->toBe('Heuristics.Limits.Exceeded.MaxRecursion')
        ->and(app(Scanner::class)->scan([UploadPictures::eicar()])->state)->toBe(ScanState::Refused);
});

it('is sound only when it stops EICAR, says so past a limit, and lets a good file through', function (string $way, bool $isSound): void {
    $this->clamd = FakeClamd::start(CarbonImmutable::parse('2027-01-02 08:24:37'), $way);

    expect(app(Scanner::class)->isSound())->toBe($isSound);
})->with([['well', true], ['nolimits', false], ['blind', false], ['wild', false]]);

it('has proved nothing when it does not answer', function (): void {
    $this->clamd = FakeClamd::start(CarbonImmutable::parse('2027-01-02 08:24:37'), 'error');
    app(Scanner::class)->isSound();
})->throws(ScannerUnavailable::class);

it('says so when nobody listens or no address is set', function (string $host): void {
    FakeClamd::ask($host, 1);

    expect(fn () => app(Scanner::class)->signatures())->toThrow(ScannerUnavailable::class)
        ->and(fn () => app(Scanner::class)->scan(['x']))->toThrow(ScannerUnavailable::class);
})->with(['127.0.0.1', '']);
