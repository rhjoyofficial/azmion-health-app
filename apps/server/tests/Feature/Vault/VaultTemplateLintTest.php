<?php

declare(strict_types=1);

use App\Core\Notify\Models\Notification;
use App\Modules\Vault\Support\VaultNotices;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;

/*
 * plan-WP-18 decision 49 (T13): a notice of the vault says that something happened and where to look. A phone shows it on a
 * locked screen, so it holds no name, no title, no value and no health word.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    $this->seed(NotificationTemplateSeeder::class);
    $this->templates = DB::table('notification_templates')->where('key', 'like', 'vault.%')->where('status', 'published')->get();
});

it('has every notice in Bangla and in English', function (): void {
    $locales = $this->templates->groupBy(fn (object $row): string => "{$row->key} {$row->channel}")
        ->map(fn ($rows): array => $rows->pluck('locale')->sort()->values()->all());

    expect($locales->keys()->all())->toEqualCanonicalizing([
        'vault.share.received in_app', 'vault.share.started in_app', 'vault.critical_alert.raised in_app', 'vault.critical_alert.escalated in_app',
        'vault.critical_alert.escalated sms', 'vault.critical_alert.doctor_acted in_app',
        'vault.report_withdrawn in_app', 'vault.report_withdrawn.doctor in_app',
    ])
        ->and($locales->unique()->values()->all())->toBe([['bn', 'en']]);
});

it('lets no value into a notice but the brand', function (): void {
    $wrong = [];
    foreach ($this->templates as $row) {
        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $row->title.' '.$row->body, $found);
        foreach (array_diff($found[1], ['brand']) as $value) {
            $wrong[] = "{$row->key} {$row->locale}: {$value}";
        }
        if (preg_match('/[{}]/', (string) preg_replace('/\{\{\s*\w+\s*\}\}/', '', $row->title.' '.$row->body)) === 1) {
            $wrong[] = "{$row->key} {$row->locale}: a brace that is no placeholder";
        }
    }

    expect($wrong)->toBe([]);
});

it('says no health word', function (): void {
    $words = '/blood|sugar|glucose|pressure|cancer|HIV|test result|diagnos|disease|medicine|prescription|রক্ত|সুগার|ডায়াবেটিস|রোগের|ওষুধ|প্রেসক্রিপশন/iu';

    expect($this->templates->filter(fn (object $row): bool => preg_match($words, $row->title.' '.$row->body) === 1)->pluck('key')->all())->toBe([]);
});

it('tells the doctor, and everybody who answers for the person, once the share has committed', function (): void {
    [$holder, $holderPerson] = PeopleFixtures::patient();
    $group = PeopleFixtures::group($holderPerson);
    $child = PeopleFixtures::dependant($group);
    [$aunt, $auntPerson] = PeopleFixtures::patient('Salma Khatun');
    PeopleFixtures::adult($group, $auntPerson);
    [$doctor, $doctorId] = VaultFixtures::doctor();

    DB::transaction(function () use ($doctorId, $child): void {
        app(VaultNotices::class)->shareReceived($doctorId, $child->id);
        app(VaultNotices::class)->shareStarted($child->id);
        expect(Notification::query()->count())->toBe(0);
    });

    expect(Notification::query()->where('template_key', 'vault.share.received')->pluck('user_id')->all())->toBe([$doctor->id])
        ->and(Notification::query()->where('template_key', 'vault.share.started')->pluck('user_id')->all())->toEqualCanonicalizing([$holder->id, $aunt->id])
        ->and(Notification::query()->where('person_id', $child->id)->count())->toBe(3);
});
