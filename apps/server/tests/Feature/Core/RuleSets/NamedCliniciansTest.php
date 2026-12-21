<?php

declare(strict_types=1);

use App\Core\RuleSets\Contracts\NamedClinicians;
use App\Core\RuleSets\Defaults\NoNamedClinicians;
use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetRefused;
use App\Core\RuleSets\RuleSetService;
use App\Core\RuleSets\RuleSetStatus;
use App\Models\User;
use Tests\Support\RuleDataFixtures;

/*
 * Outside sample mode a version is published only when its author AND its publisher are named medical leads, and the
 * two are different people (plan-WP-09 decision 15, spec/03 M11 note, RT-14). RuleSetService asks the Core contract
 * NamedClinicians; the real reader (an active ML grant and a BMDC number that does not start with SAMPLE-) is group
 * B's Foundation\Support\NamedMedicalLeads, so these cases run against a fake that names exactly the users it is
 * given, and against the fail-closed default that names nobody. In sample mode nothing of this applies.
 */

beforeEach(function (): void {
    RuleDataFixtures::boot();
    $this->rules = app(RuleSetService::class);
    $this->author = RuleDataFixtures::staff(['ML']);
    $this->publisher = RuleDataFixtures::staff(['ML']);

    // A helplines version written and submitted by $author (sample mode as it is now).
    $this->submitted = function (): RuleSet {
        RuleDataFixtures::signIn($this->author, stepUp: true);
        $draft = $this->rules->createDraft(RuleSetKind::Helplines, 'Helplines', 'Checked numbers');
        $this->rules->writeEntry($draft, null, RuleDataFixtures::validEntry(RuleSetKind::Helplines));

        return $this->rules->submit($draft);
    };
    $this->publishAs = function (User $user, RuleSet $set): RuleSet {
        RuleDataFixtures::signIn($user, stepUp: true);

        return $this->rules->publish($set);
    };
});

describe('outside sample mode', function (): void {
    beforeEach(function (): void {
        RuleDataFixtures::sampleModeOff();
    });

    it('publishes when two different named medical leads wrote and published the version', function (): void {
        RuleDataFixtures::nameMedicalLeads([$this->author->id, $this->publisher->id]);
        $set = ($this->submitted)();

        $published = ($this->publishAs)($this->publisher, $set);

        expect($published->status)->toBe(RuleSetStatus::Active)
            ->and($published->sample_mode)->toBeFalse()
            ->and($published->created_by)->toBe($this->author->id)
            ->and($published->reviewed_by)->toBe($this->publisher->id)
            ->and($published->published_by)->toBe($this->publisher->id);
    });

    it('refuses when the author is not a named medical lead', function (): void {
        RuleDataFixtures::nameMedicalLeads([$this->publisher->id]);
        $set = ($this->submitted)();

        expect(fn () => ($this->publishAs)($this->publisher, $set))->toThrow(RuleSetRefused::class, 'named medical lead')
            ->and($set->refresh()->status)->toBe(RuleSetStatus::InReview);
    });

    it('refuses when the publisher is not a named medical lead', function (): void {
        RuleDataFixtures::nameMedicalLeads([$this->author->id]);
        $set = ($this->submitted)();

        expect(fn () => ($this->publishAs)($this->publisher, $set))->toThrow(RuleSetRefused::class, 'named medical lead')
            ->and($set->refresh()->status)->toBe(RuleSetStatus::InReview);
    });

    it('refuses a named medical lead publishing their own version', function (): void {
        RuleDataFixtures::nameMedicalLeads([$this->author->id, $this->publisher->id]);
        $set = ($this->submitted)();

        expect(fn () => ($this->publishAs)($this->author, $set))->toThrow(RuleSetRefused::class, 'someone other than its author')
            ->and($set->refresh()->status)->toBe(RuleSetStatus::InReview);
    });

    it('refuses everything with the default binding, which names nobody (fail closed)', function (): void {
        // The Core default, put back over whatever Foundation binds (group B's real reader).
        app()->instance(NamedClinicians::class, new NoNamedClinicians);
        $set = ($this->submitted)();

        expect(fn () => ($this->publishAs)($this->publisher, $set))->toThrow(RuleSetRefused::class, 'named medical lead')
            ->and($set->refresh()->status)->toBe(RuleSetStatus::InReview);
    });
});

it('asks nobody to be named in sample mode: one person who is not named may write and publish', function (): void {
    app()->instance(NamedClinicians::class, new NoNamedClinicians);
    $set = ($this->submitted)();

    $published = ($this->publishAs)($this->author, $set);

    expect($published->status)->toBe(RuleSetStatus::Active)
        ->and($published->sample_mode)->toBeTrue()
        ->and($published->published_by)->toBe($this->author->id);
});
