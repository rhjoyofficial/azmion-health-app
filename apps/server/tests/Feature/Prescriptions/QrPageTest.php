<?php

declare(strict_types=1);

use App\Modules\Accounts\Models\Person;
use App\Modules\Prescriptions\Models\Prescription;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\BrokenSeal;
use Database\Factories\Prescriptions\IngredientFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\MessageFixtures;
use Tests\Support\RxFixtures;

/*
 * The page behind the QR of a paper (plan-WP-17 decisions 32 to 35). Whoever scans learns whether the paper is ours and still counts, and
 * nothing about the patient; the medicines only with the six digits printed on the paper.
 */

beforeEach(function (): void {
    $this->clock = RxFixtures::bootWithRoles();
    Queue::fake();
    config(['app.url' => 'http://localhost']);
    RxFixtures::rules(['paracetamol']);
    IngredientFactory::named('paracetamol');
    [$this->consult, $this->doctor] = RxFixtures::writing();
    Person::query()->whereKey($this->consult->person_id)->update(['display_name' => 'Rahima Khatun']);
    $this->prescription = RxFixtures::signed($this->consult);
    $this->version = PrescriptionVersion::query()->findOrFail($this->prescription->current_version_id);
    $this->number = (string) $this->version->check_number_enc;
    $this->wrong = $this->number === '111111' ? '222222' : '111111';
    $this->address = fn (int $version = 1, string $locale = 'en'): string => "/{$locale}/rx/{$this->prescription->qr_token}/{$version}";
    // Somebody in a pharmacy: no login of the doctor who has just signed.
    auth()->logout();
    $this->flushSession();
    $this->look = fn (int $version = 1, string $locale = 'en'): TestResponse => $this->get(($this->address)($version, $locale));
    $this->type = fn (string $number, string $ip = '203.0.113.7', int $version = 1): TestResponse => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->post(($this->address)($version), ['number' => $number]);
    // Signed words of the paper: what a stranger must not read.
    $this->secrets = ['Rahima', 'R. K.', 'Fever', 'PARACETAMOL', 'paracetamol', 'after food', $this->prescription->number, 'years'];
});

/** Changed behind our back, with every guard of the database switched off. */
function rxBehindOurBack(string $versionId, array $values): void
{
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('prescription_versions')->where('id', $versionId)->update($values);
    DB::statement('SET LOCAL session_replication_role = origin');
}

it('says GENUINE with the doctor, the date and how many medicines, and nothing about the patient', function (): void {
    $answer = ($this->look)()->assertOk();

    $answer->assertSeeText(['GENUINE', 'BMDC number', 'today', 'How many medicines', 'Check the address above', 'http://localhost']);
    foreach ($this->secrets as $secret) {
        expect($answer->getContent())->not->toContain($secret);
    }
    ($this->look)(1, 'bn')->assertOk()->assertSeeText(['আসল', 'ডাক্তার', 'আজ']);
});

it('needs no script, sets no cookie, is kept by nobody and tells its address to nobody', function (): void {
    $answer = ($this->look)();

    expect($answer->getContent())->not->toContain('<script', 'src=', 'http-equiv')
        ->and($answer->headers->getCookies())->toBe([])
        ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
        ->and($answer->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($answer->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($answer->headers->has('Content-Security-Policy-Report-Only'))->toBeFalse()
        ->and($answer->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and(strlen((string) $answer->getContent()))->toBeLessThan(9000);
});

it('says how old the paper is and that its days are over', function (): void {
    ($this->look)()->assertSeeText('The days of this prescription are not over.');
    $this->clock->advance('7 days');
    ($this->look)()->assertSeeText(['7 days ago', 'The course has ended.', 'GENUINE']);
    $this->clock->advance('420 days');
    ($this->look)()->assertSeeText('14 months ago');
});

it('says that a paper was replaced, and that the new one counts', function (): void {
    $this->actingAs($this->doctor);
    RxFixtures::freshLogin($this->doctor);
    RxFixtures::post("/console/prescriptions/{$this->prescription->id}/change", ['reason' => 'The dose was too high'])->assertCreated();
    ($this->look)(2)->assertNotFound()->assertSeeText('NOT FOUND');
    $draft = $this->getJson("/console/consults/{$this->consult->id}/prescription")->json('draft');
    $saved = RxFixtures::save($this->consult, [[...$draft['lines'][0], 'days' => 3]], $draft['version'])->assertOk();
    RxFixtures::post("/console/prescriptions/{$this->prescription->id}/sign", ['wordsHash' => RxFixtures::hash($this->consult, $saved->json('version'))])->assertOk();

    $day = $this->clock->now()->setTimezone('Asia/Dhaka')->format('d/m/Y');
    ($this->look)(1)->assertOk()->assertSeeText(['REPLACED', "This paper is version 1. It was replaced on {$day}. Do not sell from it."])->assertDontSeeText('GENUINE');
    ($this->look)(2)->assertOk()->assertSeeText('GENUINE');
    // An old version shows no medicines, whatever is typed.
    ($this->type)($this->number)->assertSeeText('REPLACED')->assertDontSeeText('PARACETAMOL');
});

it('says that a prescription was cancelled', function (): void {
    $this->actingAs($this->doctor);
    RxFixtures::freshLogin($this->doctor);
    RxFixtures::post("/console/prescriptions/{$this->prescription->id}/cancel", ['reason' => 'She must not take it'])->assertOk();

    ($this->look)()->assertOk()->assertSeeText(['CANCELLED', 'Do not sell'])->assertDontSeeText(['GENUINE', 'She must not take it', 'Check number']);
    ($this->type)($this->number)->assertSeeText('CANCELLED')->assertDontSeeText('PARACETAMOL');
});

it('gives one and the same page for a wrong code, a draft and a version that never was', function (): void {
    $draft = RxFixtures::draft(RxFixtures::ended());
    $code = (string) Prescription::query()->whereKey($draft->prescription_id)->value('qr_token');
    $pages = [];
    foreach (['/en/rx/'.str_repeat('A', 26).'/1', "/en/rx/{$code}/1", ($this->address)(9)] as $address) {
        $answer = $this->get($address)->assertNotFound()->assertSeeText(['NOT FOUND', 'Do not sell. Call us.']);
        $pages[] = str_replace(substr($address, 3), '', (string) $answer->getContent());
    }

    expect(array_unique($pages))->toHaveCount(1);
    $this->get('/en/rx/short/1')->assertNotFound();
});

it('does not call a paper genuine whose words or seal were touched, and tells us once a day', function (string $column): void {
    Exceptions::fake();
    rxBehindOurBack($this->version->id, [$column => DB::raw("decode(repeat('ab', ".($column === 'seal' ? 64 : 32)."), 'hex')")]);

    ($this->look)()->assertOk()->assertSeeText(['CANNOT BE CONFIRMED', 'Call us.'])->assertDontSeeText(['GENUINE', 'BMDC']);
    ($this->type)($this->number)->assertSeeText('CANNOT BE CONFIRMED')->assertDontSeeText('PARACETAMOL');
    Exceptions::assertReported(BrokenSeal::class);
    Exceptions::assertReportedCount(1);
})->with(['content_hash', 'record_hash', 'seal']);

it('goes on answering when the patient is gone and the doctor has left', function (): void {
    DB::statement('SET LOCAL session_replication_role = replica');
    DB::table('persons')->where('id', $this->prescription->person_id)->update(['deleted_at' => now()]);
    DB::table('doctors')->where('id', $this->prescription->doctor_id)->update(['status' => 'suspended', 'is_bookable' => false]);
    DB::statement('SET LOCAL session_replication_role = origin');

    ($this->look)()->assertOk()->assertSeeText('GENUINE');
});

it('shows under every address that was ever printed, and under no other name', function (): void {
    config(['app.trusted_hosts' => ['old.dorodi.example', 'other.dorodi.example']]);
    RxFixtures::checkAddress('https://old.dorodi.example');
    RxFixtures::checkAddress('');
    $path = ($this->address)();

    $this->get("https://old.dorodi.example{$path}")->assertOk()->assertSeeText('https://old.dorodi.example');
    $this->get("https://other.dorodi.example{$path}")->assertNotFound()->assertDontSeeText('GENUINE');
});

// The page itself refuses. In life a name that is on no list of ours does not come this far: TrustHosts, which is off in tests, ends it.
it('never repeats the name it was asked under when that name was never printed, on reading and on typing', function (string $host): void {
    config(['app.trusted_hosts' => ['other.dorodi.example']]);
    $address = "https://{$host}".($this->address)();

    foreach ([$this->get($address), $this->post($address, ['number' => $this->number])] as $answer) {
        expect($answer->getStatusCode())->toBe(404)
            ->and($answer->getContent())->not->toContain($host)->not->toContain('GENUINE')
            ->and(implode("\n", array_merge(...array_values($answer->headers->all()))))->not->toContain($host);
    }
})->with(['one of our other names' => ['other.dorodi.example'], 'a stranger' => ['evil.example']]);

describe('the six digits', function (): void {
    it('show the medicines, the first letters and the age group, and no name and no illness', function (): void {
        $answer = ($this->type)($this->number)->assertOk()->assertSeeText(['GENUINE', 'PARACETAMOL', 'R. K.', 'by mouth', 'for 5 days', 'Total: 10 tablets', 'Compare with the paper']);

        expect($answer->getContent())->not->toContain('Rahima', 'Khatun', 'Fever', $this->prescription->number);
    });

    it('may be typed as on the paper and in Bangla', function (): void {
        $bangla = strtr($this->number, array_combine(range('0', '9'), ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯']));

        ($this->type)(substr($this->number, 0, 3).' '.substr($this->number, 3))->assertSeeText('PARACETAMOL');
        ($this->type)($bangla)->assertSeeText('PARACETAMOL');
    });

    it('say so when they are wrong, and stop after five wrong ones of one address; right ones never count', function (): void {
        foreach (range(1, 7) as $ignored) {
            ($this->type)($this->number)->assertSeeText('PARACETAMOL');
        }
        foreach (range(1, 5) as $ignored) {
            ($this->type)($this->wrong)->assertOk()->assertSeeText('This is not the number of this paper.')->assertDontSeeText('PARACETAMOL');
        }

        ($this->type)($this->number)->assertStatus(429)->assertSeeText(['Too many wrong numbers', 'GENUINE'])->assertDontSeeText('PARACETAMOL');
        // The honest pharmacy next door goes on, and so does this one after an hour.
        ($this->type)($this->number, '203.0.113.99')->assertOk()->assertSeeText('PARACETAMOL');
        $this->travel(61)->minutes();
        ($this->type)($this->number)->assertOk()->assertSeeText('PARACETAMOL');
    });

    it('stop for the whole paper after thirty wrong ones in a day, from however many addresses', function (): void {
        foreach (range(1, 30) as $n) {
            ($this->type)($this->wrong, "198.51.100.{$n}")->assertOk();
        }

        ($this->type)($this->number, '203.0.113.99')->assertStatus(429)->assertDontSeeText('PARACETAMOL');
        ($this->look)()->assertOk()->assertSeeText('GENUINE');
    });

    it('do not count what is no number of six digits', function (): void {
        foreach (range(1, 6) as $ignored) {
            ($this->type)('12')->assertOk()->assertSeeText('This is not the number of this paper.');
        }

        ($this->type)($this->number)->assertSeeText('PARACETAMOL');
    });
});

it('never looks like NOT FOUND to who asks too often', function (): void {
    MessageFixtures::setting('rate_limits.qr_verify', [1, 1]);
    ($this->look)()->assertOk();

    ($this->look)()->assertStatus(429)->assertHeader('Retry-After')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSeeText(['TOO MANY CHECKS', 'This says nothing about the paper.'])->assertDontSeeText('NOT FOUND');
});
