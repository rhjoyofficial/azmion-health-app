<?php

declare(strict_types=1);

use App\Core\Audit\AccessBasis;
use App\Core\Audit\AuditContext;
use App\Core\Auth\Contracts\ActingForResolver;
use App\Core\Auth\Contracts\ShareResolver;
use App\Models\User;
use App\Modules\Accounts\Models\PrivacyRule;
use App\Modules\Accounts\Support\HiddenItemType;
use App\Modules\Accounts\Support\PersonAccess;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonGuard;
use App\Modules\Accounts\Support\PersonSide;
use App\Modules\Accounts\Support\PersonsNear;
use App\Modules\Accounts\Support\PrivacyFilter;
use App\Modules\Accounts\Support\Scope;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Foundation\Models\UserRole;
use App\Modules\Payments\Support\OwnDues;
use App\Modules\Payments\Support\TwoPeople;
use App\Modules\Services\Support\OrderAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AccessFixtures;
use Tests\Support\BookingFixtures;
use Tests\Support\HelperFixtures as Help;
use Tests\Support\PayFixtures;

/*
 * The fifth basis `assisted` (plan-WP-24 decision 23): an open session of a health worker opens the bookings and the payments of ONE
 * patient, and of the profile the name, the age and the sex. Nothing else, for nobody else, and not one request longer than the session.
 */

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
    [$this->user, $this->person] = BookingFixtures::signedUp();
    $this->worker = Help::worker();
});

describe('what a session opens', function (): void {
    it('is bookings, payments and the profile, out of every scope there is', function (): void {
        Help::session($this->worker, $this->person);
        $opened = array_filter(Scope::cases(), fn (Scope $scope): bool => Help::basis($this->worker, $this->person, $scope) !== null);

        expect(array_map(fn (Scope $scope): string => $scope->value, array_values($opened)))->toBe(['profile', 'bookings', 'payments'])
            ->and(Help::basis($this->worker, $this->person))->toBe(PersonBasis::Assisted);
    });

    it('is no scope at all without a session', function (Scope $scope): void {
        expect(Help::basis($this->worker, $this->person, $scope))->toBeNull();
    })->with(Scope::cases());

    it('is name, age and sex of the profile, and no field to change', function (): void {
        Help::session($this->worker, $this->person);
        $access = app(PersonAccess::class);

        expect($access->readableFields($this->worker, $this->person->id))->toBe(['display_name', 'age', 'sex'])
            ->and($access->editableFields($this->worker, $this->person->id))->toBe([]);
    });

    it('is no single paper either', function (): void {
        Help::session($this->worker, $this->person);

        expect(app(PersonAccess::class)->basis($this->worker, $this->person->id, Scope::VaultItem, (string) Str::uuid7()))->toBeNull();
    });

    it('shows nothing the patient hid', function (): void {
        Help::session($this->worker, $this->person);
        $consult = (string) Str::uuid7();
        PrivacyRule::factory()->create(['person_id' => $this->person->id, 'item_type' => HiddenItemType::Consult->value, 'item_id' => $consult]);
        $filter = app(PrivacyFilter::class);

        expect($filter->hides($this->worker, $this->person->id, HiddenItemType::Consult->value, $consult))->toBeTrue()
            ->and($filter->hides($this->worker, $this->person->id, HiddenItemType::Consult->value, (string) Str::uuid7()))->toBeFalse();
    });
});

describe('who it is for', function (): void {
    it('is this worker and this patient', function (): void {
        [, $other] = BookingFixtures::signedUp();
        $child = BookingFixtures::child($this->person);
        Help::session($this->worker, $this->person);

        expect(Help::basis($this->worker, $other))->toBeNull()->and(Help::basis($this->worker, $child))->toBeNull()
            ->and(Help::basis(Help::worker(), $this->person))->toBeNull();
    });

    it('is not the login of the worker as a patient', function (): void {
        [$asPatient] = BookingFixtures::signedUp();
        PayFixtures::samePhone($this->worker, $asPatient);
        Help::session($this->worker, $this->person);

        expect(Help::basis($asPatient, $this->person))->toBeNull()->and(Help::basis($this->worker, $this->person))->toBe(PersonBasis::Assisted);
    });

    it('is nobody of the own family of the worker, whichever login the family knows', function (string $who): void {
        $family = match ($who) {
            'the worker' => $this->person,
            'their child' => BookingFixtures::child($this->person),
            'whom they care for' => (function () {
                [, $cared] = BookingFixtures::signedUp();
                $this->user = BookingFixtures::caregiver($cared, ['bookings']);

                return $cared;
            })(),
            default => throw new LogicException($who),
        };
        // The session first: the phone may become the same afterwards.
        Help::session($this->worker, $family);
        expect(Help::basis($this->worker, $family))->toBe(PersonBasis::Assisted);

        PayFixtures::samePhone($this->worker, $this->user);

        expect(Help::basis($this->worker, $family))->toBeNull();
    })->with(['the worker', 'their child', 'whom they care for']);
});

describe('how long it lasts', function (): void {
    it('is over at the next request once the session has ended', function (array $end): void {
        $session = Help::session($this->worker, $this->person);
        expect(Help::basis($this->worker, $this->person))->toBe(PersonBasis::Assisted);

        $session->update(['closed_at' => CarbonImmutable::now(), ...$end]);

        expect(Help::basis($this->worker, $this->person))->toBeNull()->and(Help::basis($this->worker, $this->person, Scope::Profile))->toBeNull();
    })->with([[['status' => 'closed', 'closed_by' => 'patient']], [['status' => 'expired', 'closed_by' => 'time']]]);

    it('is over at its hour, although no job has marked it yet', function (): void {
        Help::session($this->worker, $this->person, ['expires_at' => CarbonImmutable::now()->addHours(4)]);

        $this->clock->advance('3 hours 59 minutes');
        expect(Help::basis($this->worker, $this->person))->toBe(PersonBasis::Assisted);
        $this->clock->advance('1 minute');
        expect(Help::basis($this->worker, $this->person))->toBeNull();
    });

    it('ends with the login, the role and the patient', function (Closure $change): void {
        Help::session($this->worker, $this->person);
        $change->call($this);

        expect(Help::basis($this->worker, $this->person))->toBeNull();
    })->with([
        'the worker is locked' => [fn () => User::query()->whereKey($this->worker->id)->update(['status' => 'locked'])],
        'the role is taken away' => [fn () => UserRole::query()->where('user_id', $this->worker->id)->update(['revoked_at' => CarbonImmutable::now()])],
        'the role loses the right' => [fn () => DB::delete("DELETE FROM role_permissions WHERE permission_id = (SELECT id FROM permissions WHERE key = 'accounts.assist.lookup_phone')")],
        'the patient is removed' => [fn () => DB::update('UPDATE persons SET deleted_at = now() WHERE id = ?', [$this->person->id])],
    ]);

    it('is asked again in one request after forget()', function (): void {
        $session = Help::session($this->worker, $this->person);
        $access = app(PersonAccess::class);
        expect($access->basis($this->worker, $this->person->id, Scope::Bookings))->toBe(PersonBasis::Assisted);

        $session->update(['status' => 'closed', 'closed_at' => CarbonImmutable::now(), 'closed_by' => 'patient']);
        $access->forget();

        expect($access->basis($this->worker, $this->person->id, Scope::Bookings))->toBeNull();
    });
});

describe('the doors of the patient stay shut', function (): void {
    beforeEach(function (): void {
        Help::session($this->worker, $this->person);
        $this->id = $this->person->id;
    });

    it('is no for the guard that every page of a patient asks', function (Scope $scope): void {
        expect(fn () => app(PersonGuard::class)->authorize($this->worker, $this->id, $scope))->toThrow(NotFoundHttpException::class)
            ->and(app(PersonGuard::class)->basisOf($this->worker, $this->id, $scope))->toBeNull();
    })->with([Scope::Bookings, Scope::Payments, Scope::Profile]);

    it('is no at the bookings, until a page of the worker asks for itself', function (): void {
        $booking = Booking::factory()->create(['person_id' => $this->id]);
        $access = app(BookingAccess::class);

        expect(fn () => $access->reader($this->worker, $this->id))->toThrow(NotFoundHttpException::class)
            ->and(fn () => $access->side($this->worker, $this->id))->toThrow(NotFoundHttpException::class)
            ->and(fn () => $access->find($this->worker, $this->id, $booking->id))->toThrow(NotFoundHttpException::class)
            ->and(fn () => $access->openAsPayer($this->worker, $booking->id))->toThrow(NotFoundHttpException::class)
            ->and($access->isSide($this->worker, $this->id))->toBeFalse()->and($access->opensForm($this->worker, $this->id))->toBeFalse()
            ->and($access->sees($this->worker, $booking))->toBeFalse()->and($access->visible($this->worker, $this->id)->count())->toBe(0)
            ->and($access->homeArea($this->worker, $this->id))->toBeNull();
    });

    it('is no for orders and for open dues', function (): void {
        expect(fn () => app(OrderAccess::class)->side($this->worker, $this->id))->toThrow(NotFoundHttpException::class)
            ->and(app(OwnDues::class)->mayPay($this->worker, $this->id))->toBeFalse();
    });

    it('is no for whoever asks for a share or for somebody who acts for the patient', function (string $scope): void {
        expect(app(ActingForResolver::class)->actsFor($this->worker, $this->id, $scope))->toBeFalse()
            ->and(app(ShareResolver::class)->hasShare($this->worker, $this->id, $scope))->toBeFalse();
    })->with(['bookings', 'payments', 'profile']);

    it('sends the worker no news of the patient', function (): void {
        expect(app(PersonSide::class)->userIds($this->id, Scope::Bookings))->toBe([$this->user->id])
            ->and(app(PersonSide::class)->ofMany([$this->id], Scope::Bookings))->toBe([$this->id => [$this->user->id]]);
    });
});

describe('the door of the worker', function (): void {
    it('says yes, and the audit log learns who helps whom', function (): void {
        Help::session($this->worker, $this->person);

        expect(app(PersonGuard::class)->authorizeHelper($this->worker, $this->person->id, Scope::Bookings))->toBe(PersonBasis::Assisted)
            ->and(app(AuditContext::class)->actorRole())->toBe('HW')
            ->and(app(AuditContext::class)->actingForPersonId())->toBe($this->person->id)
            ->and(PersonAccess::accessBasis(PersonBasis::Assisted))->toBe(AccessBasis::ActingFor);
    });

    it('is a 404 for another scope, without a session, and for the patient', function (): void {
        $guard = app(PersonGuard::class);
        expect(fn () => $guard->authorizeHelper($this->worker, $this->person->id, Scope::Bookings))->toThrow(NotFoundHttpException::class);

        Help::session($this->worker, $this->person);
        app(PersonAccess::class)->forget();

        expect(fn () => $guard->authorizeHelper($this->worker, $this->person->id, Scope::Consults))->toThrow(NotFoundHttpException::class)
            ->and(fn () => $guard->authorizeHelper($this->user, $this->person->id, Scope::Bookings))->toThrow(NotFoundHttpException::class);
    });
});

describe('nobody decides about a patient they are helping', function (): void {
    it('counts an open session as standing by, whatever the hour and the state of the login', function (): void {
        $session = Help::session($this->worker, $this->person);
        $stands = function (): bool {
            app()->forgetScopedInstances();

            return app(PersonAccess::class)->standsBy($this->worker, $this->person->id);
        };
        expect($stands())->toBeTrue()->and(app(PersonsNear::class)->of($this->worker))->toContain($this->person->id)
            ->and(app(TwoPeople::class)->isOwn($this->worker, $this->user->id, $this->person->id))->toBeTrue();

        $this->clock->advance('5 hours');
        User::query()->whereKey($this->worker->id)->update(['status' => 'locked']);
        expect($stands())->toBeTrue()->and(app(PersonsNear::class)->of($this->worker))->toContain($this->person->id);

        $session->update(['status' => 'expired', 'closed_at' => CarbonImmutable::now(), 'closed_by' => 'time']);
        expect($stands())->toBeFalse()->and(app(PersonsNear::class)->of($this->worker))->not->toContain($this->person->id);
    });

    it('names the patient also to the other login of the same human', function (): void {
        [$asPatient] = BookingFixtures::signedUp();
        PayFixtures::samePhone($this->worker, $asPatient);
        Help::session($this->worker, $this->person);

        expect(app(PersonsNear::class)->of($asPatient))->toContain($this->person->id)
            ->and(app(PersonsNear::class)->besidesHelping($asPatient))->not->toContain($this->person->id);
    });
});

it('asks no question of its own about sessions for a login that has none open', function (): void {
    [$stranger] = BookingFixtures::signedUp();
    app()->forgetScopedInstances();
    DB::enableQueryLog();

    app(PersonAccess::class)->basis($stranger, $this->person->id, Scope::Bookings);

    $about = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => str_contains($query, 'assist_sessions'));
    // The facts about the two bring it with them; the look at the session itself is only for who has one.
    expect($about)->toHaveCount(1)->and(implode('', $about))->toContain('AS session')->not->toContain('JOIN users w');
});
