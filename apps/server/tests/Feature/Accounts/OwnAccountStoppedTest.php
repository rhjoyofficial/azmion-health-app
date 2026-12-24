<?php

declare(strict_types=1);

use App\Core\Notify\Sms\SmsSender;
use App\Models\User;
use App\Modules\Accounts\Models\AccountInvitation;
use App\Modules\Accounts\Models\Person;
use Database\Seeders\Core\NotificationTemplateSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessFixtures;
use Tests\Support\DeletionFixtures;
use Tests\Support\OwnMoveFixtures;
use Tests\Support\PeopleFixtures;

/*
 * Finding 2 of the final walk of WP-08 (plan-WP-08 decisions 38 and 42): one parent stops a move the other parent started,
 * and nobody was told. The one who started it hears it in the app; the young person who got the text about the move gets one
 * more, that it was stopped. Our records keep the number of an invitation only as an index that cannot be read back, so the
 * text goes to a number that has an account.
 */

const OAX_NOTICE = 'accounts.own_account_move_stopped';
const OAX_TEXT = 'accounts.invitation_stopped';

beforeEach(function (): void {
    $this->clock = AccessFixtures::boot();
});

/** A move Karim started, Salma may stop, Farid has an account. @return array{0: User, 1: User, 2: User, 3: Person, 4: AccountInvitation} */
function oaxMove(): array
{
    [$holder, , $group, $child] = OwnMoveFixtures::family();
    [$salma] = OwnMoveFixtures::manager($group);
    [$young] = OwnMoveFixtures::young();
    $move = OwnMoveFixtures::started($holder, $child, $young);
    test()->clock->advance('5 minutes');

    return [$holder, $salma, $young, $child, $move->refresh()];
}

function oaxCancel(User $by, Person $child, AccountInvitation $move): TestResponse
{
    PeopleFixtures::web($by);

    return PeopleFixtures::form('delete', "/app/people/{$child->id}/own-account/{$move->id}", [], "/app/people/{$child->id}/own-account");
}

it('tells the one who started the move and the young person, once, also on a second press', function (): void {
    [$holder, $salma, $young, $child, $move] = oaxMove();

    oaxCancel($salma, $child, $move)->assertStatus(303)->assertSessionHasNoErrors();
    oaxCancel($salma, $child, $move);

    $notice = PeopleFixtures::notice(OAX_NOTICE);
    expect(AccessFixtures::notices($holder, OAX_NOTICE))->toBe(1)
        ->and(AccessFixtures::notices($salma, OAX_NOTICE))->toBe(0)
        ->and(AccessFixtures::notices($young, OAX_NOTICE))->toBe(0)
        ->and($notice->person_id)->toBe($child->id)
        // The name as the family page shows it, never the one of the account, and no number.
        ->and($notice->body_enc)->toContain('Farid')->not->toContain('Farid Ali')->not->toContain(substr((string) $young->phone_enc, -3))
        ->and(AccessFixtures::texts((string) $young->phone_enc, OAX_TEXT))->toHaveCount(1)
        // It names nobody, as the first text.
        ->and(AccessFixtures::texts((string) $young->phone_enc, OAX_TEXT)[0])->not->toContain('Farid')->not->toContain('Salma')->not->toContain('Karim');
});

it('writes the text in the language of the first one', function (string $locale): void {
    [$holder, , $group, $child] = OwnMoveFixtures::family();
    [$salma] = OwnMoveFixtures::manager($group);
    [$young] = OwnMoveFixtures::young();
    DB::table('users')->where('id', $young->id)->update(['locale' => $locale]);
    $move = OwnMoveFixtures::started($holder, $child, $young);

    oaxCancel($salma, $child, $move)->assertSessionHasNoErrors();

    $phone = (string) $young->phone_enc;
    foreach (['accounts.invitation_received', OAX_TEXT] as $key) {
        $words = explode('{{brand}}', NotificationTemplateSeeder::ACCOUNTS_SMS[$key][$locale === 'bn' ? 0 : 1]);
        expect(AccessFixtures::texts($phone, $key))->toHaveCount(1)->and(AccessFixtures::texts($phone, $key)[0])->toEndWith(end($words));
    }
})->with(['bn', 'en']);

it('sends the starter no notice of their own cancel, the young person still gets the text', function (): void {
    [$holder, , $young, $child, $move] = oaxMove();

    oaxCancel($holder, $child, $move)->assertSessionHasNoErrors();

    expect(DB::table('notifications')->where('template_key', OAX_NOTICE)->count())->toBe(0)
        ->and(AccessFixtures::texts((string) $young->phone_enc, OAX_TEXT))->toHaveCount(1);
});

it('sends no text to somebody who got none about the move, and none to an account that is switched off', function (string $why): void {
    [$holder, $salma, $young, $child, $move] = oaxMove();
    match ($why) {
        'silent' => DB::table('account_invitations')->where('id', $move->id)->update(['sms_sent_at' => null]),
        'off' => DeletionFixtures::off(Person::query()->where('user_id', $young->id)->sole(), $young),
    };
    $before = count(AccessFixtures::texts((string) $young->phone_enc, OAX_TEXT));

    oaxCancel($salma, $child, $move)->assertSessionHasNoErrors();

    expect($before)->toBe(0)->and(AccessFixtures::texts((string) $young->phone_enc, OAX_TEXT))->toBe([])
        ->and(AccessFixtures::notices($holder, OAX_NOTICE))->toBe(1);
})->with(['silent', 'off']);

it('tells a starter who left the family nothing about the child', function (): void {
    [$holder, $salma, , $child, $move] = oaxMove();
    DB::table('family_members')->where('person_id', Person::query()->where('user_id', $holder->id)->value('id'))->update(['can_manage_dependants' => false]);

    oaxCancel($salma, $child, $move)->assertSessionHasNoErrors();

    expect(AccessFixtures::notices($holder, OAX_NOTICE))->toBe(0);
});

it('stops the move also when the text cannot be sent', function (): void {
    [$holder, $salma, , $child, $move] = oaxMove();
    app()->instance(SmsSender::class, new class implements SmsSender
    {
        public function available(): bool
        {
            return true;
        }

        public function send(string $to, string $body, string $templateKey): void
        {
            throw new RuntimeException('the gateway is down');
        }
    });

    oaxCancel($salma, $child, $move)->assertStatus(303)->assertSessionHasNoErrors();

    expect($move->refresh()->status)->toBe('cancelled')->and(AccessFixtures::notices($holder, OAX_NOTICE))->toBe(1);
});
