<?php

declare(strict_types=1);

use App\Core\Http\PublicUrl;
use App\Modules\Support\Jobs\ComplaintClockJob;
use App\Modules\Support\Models\Complaint;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Support\ComplaintNews;
use App\Modules\Support\Support\ContactNews;
use Illuminate\Support\Facades\DB;
use Tests\Support\CalendarFixtures;
use Tests\Support\ComplaintFixtures;
use Tests\Support\SupportFixtures;

/*
 * The messages of the contact page on the desk (plan-WP-15 decision 32, T13, T14): who reads which, that a complaint ends only as a real
 * one, and that nobody makes one disappear alone.
 */

beforeEach(function (): void {
    $this->clock = SupportFixtures::boot();
    $this->office = SupportFixtures::staff();
    $this->admin = SupportFixtures::staff(['ADM'], 'Ada Admin');
    $this->lead = SupportFixtures::staff(['ML'], 'Mina Lead');
    $this->plain = wp15bContactRow();
    $this->complaint = wp15bContactRow(['topic' => 'complaint', 'phone_enc' => '+8801711000092', 'body_enc' => 'Nobody called me back.']);
});

/** @param  array<string, mixed>  $values */
function wp15bContactRow(array $values = []): ContactMessage
{
    $now = test()->clock->now();

    return ContactMessage::factory()->create(['created_at' => $now, 'due_at' => $now->addDay(), ...$values]);
}

function wp15bContactUrl(ContactMessage $message, string $step = ''): string
{
    return "/admin/support/contact/{$message->id}".($step === '' ? '' : "/{$step}");
}

it('shows operations that a complaint waits, and its words only to the admins and the medical lead', function (): void {
    $rows = collect(SupportFixtures::page($this->office, '/admin/support/contact')['list']['data'])->keyBy('id');
    expect($rows)->toHaveCount(2)->and($rows[$this->plain->id]['url'])->toBe(wp15bContactUrl($this->plain))
        ->and($rows[$this->complaint->id])->toMatchArray(['number' => $this->complaint->number, 'topic' => 'complaint', 'url' => null, 'handledBy' => null])
        ->and(json_encode($rows))->not->toContain('Karim')->not->toContain('Nobody called');
    SupportFixtures::get($this->office, wp15bContactUrl($this->complaint))->assertNotFound();
    foreach (['take', 'seen', 'hand-over', 'number', 'complaint', 'done', 'spam'] as $step) {
        SupportFixtures::post($this->office, wp15bContactUrl($this->complaint, $step), ['note' => 'x', 'topic' => 'other', 'clinical' => false, 'whom' => 'nobody'])->assertNotFound();
    }

    expect(array_column(SupportFixtures::page($this->lead, '/admin/support/contact')['list']['data'], 'id'))->toBe([$this->complaint->id])
        ->and(SupportFixtures::page($this->lead, wp15bContactUrl($this->complaint))['message']['words'])->toBe('Nobody called me back.');
    SupportFixtures::get($this->lead, wp15bContactUrl($this->plain))->assertNotFound();
    expect(SupportFixtures::page($this->admin, '/admin/support/contact')['list']['data'])->toHaveCount(2);
    foreach ([['FIN'], ['CE']] as $roles) {
        SupportFixtures::get(SupportFixtures::staff($roles, 'Somebody Else'), '/admin/support/contact')->assertForbidden();
    }
});

it('is a 404 for whoever has the number of the writer, and tells them nothing', function (): void {
    $twin = SupportFixtures::staff(['ADM'], 'Twin Admin');
    $mine = wp15bContactRow(['topic' => 'complaint', 'phone_enc' => $twin->phone_enc]);

    SupportFixtures::get($twin, wp15bContactUrl($mine))->assertNotFound();
    expect(array_column(SupportFixtures::page($twin, '/admin/support/contact')['list']['data'], 'id'))->not->toContain($mine->id);
    SupportFixtures::get($this->admin, wp15bContactUrl($mine))->assertOk();

    $this->clock->advance('25 hours');
    app()->forgetScopedInstances();
    app()->call([new ComplaintClockJob, 'handle']);
    app()->call([new ComplaintClockJob, 'handle']);
    $told = DB::table('notifications')->where('template_key', ContactNews::LATE)->get(['user_id', 'data']);
    // Three are late: the admin hears of each once, the twin not of their own.
    expect($told->where('user_id', $this->admin->id))->toHaveCount(3)->and($told->where('user_id', $twin->id))->toHaveCount(2);
});

it('masks the number, gives it on a press and writes that down', function (): void {
    expect(json_encode(SupportFixtures::page($this->office, wp15bContactUrl($this->plain))))->not->toContain('1711000091');
    SupportFixtures::post($this->office, wp15bContactUrl($this->plain, 'number'))->assertOk()->assertJson(['phone' => '+8801711000091']);
    expect(DB::table('audit_logs')->where('action', 'support.number_shown')->where('actor_user_id', $this->office->id)->count())->toBe(1);
});

it('is ended by whoever has taken it, with a word about what was done', function (): void {
    SupportFixtures::post($this->office, wp15bContactUrl($this->plain, 'done'), ['note' => 'Called.'])->assertSessionHasErrors('form');
    SupportFixtures::post($this->office, wp15bContactUrl($this->plain, 'take'))->assertSessionHasNoErrors();
    SupportFixtures::post(SupportFixtures::staff(['OPS'], 'Other Office'), wp15bContactUrl($this->plain, 'take'))->assertSessionHasErrors('form');
    SupportFixtures::post($this->office, wp15bContactUrl($this->plain, 'done'), ['note' => ' '])->assertSessionHasErrors('note');
    SupportFixtures::post($this->office, wp15bContactUrl($this->plain, 'done'), ['note' => 'Called, Friday 10:00.'])->assertSessionHasNoErrors();

    expect($this->plain->refresh()->only(['status', 'outcome_note_enc', 'done_by']))->toBe(['status' => 'done', 'outcome_note_enc' => 'Called, Friday 10:00.', 'done_by' => $this->office->id]);
    SupportFixtures::post($this->office, wp15bContactUrl($this->plain, 'spam'), ['note' => 'No.'])->assertSessionHasErrors('form');
});

it('goes to the admins and the medical lead when operations hand it over, for good', function (): void {
    SupportFixtures::post($this->office, wp15bContactUrl($this->plain, 'take'));
    SupportFixtures::post($this->office, wp15bContactUrl($this->plain, 'hand-over'))->assertRedirect(PublicUrl::to('/admin/support/contact'));

    expect($this->plain->refresh()->only(['assigned_to', 'status']))->toBe(['assigned_to' => null, 'status' => 'open'])->and($this->plain->handed_over_at)->not->toBeNull()
        ->and(ComplaintFixtures::told(ComplaintNews::WAITING))->toEqualCanonicalizing([$this->admin->id, $this->lead->id]);
    SupportFixtures::get($this->office, wp15bContactUrl($this->plain))->assertNotFound();
    SupportFixtures::get($this->lead, wp15bContactUrl($this->plain))->assertOk();
});

it('makes a real complaint of it: the kept words, a number, a date from the day of writing, and only then it is done', function (): void {
    $colleague = SupportFixtures::staff(['OPS'], 'Omar Office');
    $this->clock->advance('2 hours');
    SupportFixtures::post($this->lead, wp15bContactUrl($this->complaint, 'take'))->assertSessionHasNoErrors();
    SupportFixtures::post($this->lead, wp15bContactUrl($this->complaint, 'done'), ['note' => 'Fine.'])->assertSessionHasErrors('form');
    SupportFixtures::post($this->lead, wp15bContactUrl($this->complaint, 'spam'), ['note' => 'No.'])->assertSessionHasErrors('form');
    $make = fn (array $data) => SupportFixtures::post($this->lead, wp15bContactUrl($this->complaint, 'complaint'), ['topic' => 'other', 'clinical' => false, 'whom' => 'nobody', ...$data]);
    $make(['whom' => null])->assertSessionHasErrors('whom');
    $make(['whom' => 'doctor'])->assertSessionHasErrors('doctor');
    $make(['whom' => 'colleague', 'about' => $this->lead->id])->assertSessionHasErrors('about');
    expect(Complaint::query()->count())->toBe(0);

    $make(['whom' => 'colleague', 'about' => $colleague->id])->assertSessionHasNoErrors();
    ComplaintFixtures::settle();
    $case = Complaint::query()->sole();
    expect($case->only(['raised_by', 'about_user_id', 'contact_message_id', 'description_enc', 'status', 'person_id']))->toBe([
        'raised_by' => $this->lead->id, 'about_user_id' => $colleague->id, 'contact_message_id' => $this->complaint->id, 'description_enc' => 'Nobody called me back.', 'status' => 'open', 'person_id' => null,
    ])
        ->and($case->due_at->toIso8601ZuluString())->toBe('2027-01-22T17:59:59Z')
        ->and($this->complaint->refresh()->only(['status', 'outcome_note_enc']))->toBe(['status' => 'done', 'outcome_note_enc' => $case->number])
        ->and(ComplaintFixtures::told(ComplaintNews::WAITING))->toContain($this->admin->id)->not->toContain($colleague->id);
    SupportFixtures::get($colleague, "/admin/complaints/{$case->id}")->assertNotFound();
    // Whoever filed it is one of ours: no answer of it goes out to them.
    expect(DB::table('notifications')->where('template_key', ComplaintNews::ANSWERED)->count())->toBe(0);
});

it('finds the doctor it is about by name or register number', function (): void {
    $row = DB::table('doctors')->where('id', CalendarFixtures::doctor())->first(['id', 'full_name', 'bmdc_number']);
    SupportFixtures::post($this->admin, wp15bContactUrl($this->complaint, 'take'));
    $found = fn (string $asked): ?array => SupportFixtures::page($this->admin, wp15bContactUrl($this->complaint).'?doctor='.urlencode($asked))['doctors'];

    expect(array_column($found($row->bmdc_number), 'id'))->toBe([$row->id])->and($found('%'))->toBeNull()->and($found('%%'))->toBe([]);
    SupportFixtures::post($this->admin, wp15bContactUrl($this->complaint, 'complaint'), ['topic' => 'doctor_conduct', 'clinical' => true, 'whom' => 'doctor', 'doctor' => $row->id])->assertSessionHasNoErrors();
    expect(Complaint::query()->sole()->about_doctor_id)->toBe($row->id);
});

it('calls a complaint spam only by an admin, and every other admin hears of it', function (): void {
    $second = SupportFixtures::staff(['ADM'], 'Second Admin');
    SupportFixtures::post($this->admin, wp15bContactUrl($this->complaint, 'take'));
    SupportFixtures::post($this->admin, wp15bContactUrl($this->complaint, 'spam'), ['note' => 'An advertisement.'])->assertSessionHasNoErrors();

    expect($this->complaint->refresh()->status)->toBe('spam')->and(ComplaintFixtures::told(ContactNews::SPAM))->toBe([$second->id]);
});

it('does not end while a danger word waits, and a newer one is not seen by an old page', function (): void {
    $urgent = wp15bContactRow(['urgent_at' => $this->clock->now(), 'phone_enc' => '+8801711000093']);
    $page = fn (): array => SupportFixtures::page($this->office, wp15bContactUrl($urgent))['message'];
    expect(array_column(SupportFixtures::page($this->office, '/admin/support/contact')['urgent'], 'id'))->toBe([$urgent->id])->and($page()['urgentAt'])->not->toBeNull();
    SupportFixtures::post($this->office, wp15bContactUrl($urgent, 'take'));
    SupportFixtures::post($this->office, wp15bContactUrl($urgent, 'done'), ['note' => 'Called.'])->assertSessionHasErrors('form');
    SupportFixtures::post($this->office, wp15bContactUrl($urgent, 'seen'))->assertSessionHasErrors('form');
    SupportFixtures::post($this->office, wp15bContactUrl($urgent, 'seen'), ['urgent_at' => $page()['urgentAt']])->assertSessionHasNoErrors();
    expect($page())->toMatchArray(['urgentAt' => null, 'seenBy' => 'Nadia Office']);
    SupportFixtures::post($this->office, wp15bContactUrl($urgent, 'done'), ['note' => 'Called.'])->assertSessionHasNoErrors();
});

it('puts whoever is shown in a video on top', function (): void {
    $shown = wp15bContactRow(['topic' => 'shown_in_video', 'phone_enc' => '+8801711000094', 'due_at' => $this->clock->now()->addDays(3)]);

    expect(array_column(SupportFixtures::page($this->office, '/admin/support/contact')['videos'], 'id'))->toBe([$shown->id]);
});
