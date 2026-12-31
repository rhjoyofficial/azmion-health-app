<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\OfficeFixtures;
use Tests\Support\RosterFixtures;
use Tests\Support\TalkFixtures;
use Tests\Support\VisitAiFixtures;

/* The medical lead looks at what the AI wrote about one consult: with a written reason, every look in both logs (plan-WP-20, routes of 20b). */

beforeEach(function (): void {
    FlowsFixtures::boot();
    BookingFixtures::shop();
    TalkFixtures::writes(VisitAiFixtures::service());
    [$user, $this->person] = BookingFixtures::signedUp();
    $this->talk = TalkFixtures::on(VisitAiFixtures::visit($user, $this->person->id, RosterFixtures::doctor(['DUT'], 'Farhana Haque')->id));
    $this->talk->piece('doctor');
    $this->talk->over();
    app()->forgetScopedInstances();
    $this->at = "/admin/consults/{$this->talk->consultId}/ai";
});

afterEach(fn () => ApplyFixtures::forgetObjects());

it('shows nothing before there is a reason, then the drafts and the text, and writes down who looked and why', function (): void {
    OfficeFixtures::signIn(AccessFixtures::staff(['ML']));
    expect(OfficeFixtures::visit($this->at)->assertOk()->getContent())->not->toContain(TalkFixtures::NOTE);
    $this->postJson($this->at, ['reason' => 'too short'])->assertUnprocessable();
    expect(DB::table('access_logs')->where('person_id', $this->person->id)->count())->toBe(0);

    $answer = $this->postJson($this->at, ['reason' => 'A complaint about this consult'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();

    expect($answer['ai']['mayDecide'])->toBeFalse()->and($answer['ai']['drafts']['soap']['items'][0]['text'])->toBe(TalkFixtures::NOTE)
        ->and($answer['talk']['data'][0]['text'])->toBe(TalkFixtures::SAID)
        ->and(DB::table('access_logs')->where('person_id', $this->person->id)->pluck('basis')->all())->toBe(['staff_permission'])
        ->and(DB::table('audit_logs')->where('action', 'ai.aids_read')->value('reason'))->toBe('A complaint about this consult');
});

it('is closed to every other role, and the same 404 for a consult that is not there', function (): void {
    foreach (['OPS', 'FIN', 'CE'] as $role) {
        OfficeFixtures::signIn(AccessFixtures::staff([$role]));
        $this->postJson($this->at, ['reason' => 'A complaint about this consult'])->assertForbidden();
    }
    OfficeFixtures::signIn(AccessFixtures::staff(['ML']));
    $this->postJson('/admin/consults/'.Str::uuid().'/ai', ['reason' => 'A complaint about this consult'])->assertNotFound();
});
