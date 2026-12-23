<?php

declare(strict_types=1);

use App\Core\Audit\AuditField;
use App\Models\User;
use App\Modules\Admin\Models\CmsTopic;
use Tests\Support\SettingsFixtures;

/* The blog topic as a plain model (plan-WP-10 decision 22a, round 1): what the audit log keeps of it and who reaches it. */

it('declares every field a topic change is audited with, in clear: a topic is a public word', function (): void {
    expect((new CmsTopic)->auditFields())->toBe([
        'slug' => AuditField::Clear,
        'name_bn' => AuditField::Clear,
        'name_en' => AuditField::Clear,
        'sort' => AuditField::Clear,
        'is_active' => AuditField::Clear,
    ]);
});

it('makes a topic the database accepts, active and first in the order unless a test says otherwise', function (): void {
    $topic = CmsTopic::factory()->create()->refresh();
    $off = CmsTopic::factory()->off()->create(['sort' => 7])->refresh();

    expect($topic->is_active)->toBeTrue()->and($topic->sort)->toBe(0)
        ->and($topic->slug)->toMatch('/\A[a-z0-9]+(-[a-z0-9]+)*\z/')
        ->and($off->is_active)->toBeFalse()->and($off->sort)->toBe(7)
        ->and($off->slug)->not->toBe($topic->slug);
});

it('is reached through a route only by who may edit website content', function (): void {
    SettingsFixtures::bootRoutes();
    CmsTopic::factory()->create();
    $editor = SettingsFixtures::adminLogin(['CE']);
    $other = SettingsFixtures::adminLogin(['OPS']);

    expect(CmsTopic::query()->visibleTo($editor)->count())->toBe(1)
        ->and(CmsTopic::query()->visibleTo($other)->count())->toBe(0)
        ->and(CmsTopic::query()->visibleTo(User::factory()->create())->count())->toBe(0)
        ->and(CmsTopic::query()->visibleTo(null)->count())->toBe(0);
});
