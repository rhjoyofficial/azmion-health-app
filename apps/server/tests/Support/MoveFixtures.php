<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Crypto\BlindIndex;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Actions\FreezeFromLink;
use App\Modules\Accounts\Actions\Moves\ApproveSupportNumberMove;
use App\Modules\Accounts\Actions\Moves\CheckSupportNumberMove;
use App\Modules\Accounts\Models\PhoneChangeRequest;
use App\Modules\Foundation\Actions\IssueTicket;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodePurpose;
use App\Modules\Foundation\Support\TicketKind;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** Fixtures of the support number move tests (plan-WP-08 decision 37): the guest's code, ticket, form and photo. */
final class MoveFixtures
{
    public const string API = '/api/v1/phone-change-requests';

    public const string WEB = '/app/lost-number';

    /** A guest's code request on the web page or the API, answered as JSON so a refusal shows its problem. */
    public static function sendCode(string $side, string $phone, array $more = []): TestResponse
    {
        return test()->postJson(self::base($side).'/code', ['phone' => $phone] + $more);
    }

    public static function verifyCode(string $side, string $phone, string $code): TestResponse
    {
        return test()->postJson(self::base($side).'/verify', ['phone' => $phone, 'code' => $code]);
    }

    public static function base(string $side): string
    {
        return $side === 'web' ? self::WEB : self::API;
    }

    /** The guest proves a new number through the API and holds its ticket. */
    public static function ticket(string $phone): string
    {
        self::sendCode('api', $phone)->assertStatus(202);

        return (string) self::verifyCode('api', $phone, (string) FlowsFixtures::code($phone))->assertOk()->json('ticket');
    }

    /** A live phone_move_new code of $phone, sent without the routes. */
    public static function guestCode(string $phone, Surface $surface = Surface::PatientApp): string
    {
        app(RequestCode::class)->handle($phone, 'x', $surface, 'en', null, CodePurpose::PhoneMoveNew);

        return (string) FlowsFixtures::code($phone);
    }

    /** A wrong 6-digit code. */
    public static function wrong(string $right): string
    {
        return $right === '000000' ? '111111' : '000000';
    }

    /** A new global value of a setting. */
    public static function setting(string $key, mixed $value): void
    {
        app(SettingsService::class)->asSystem()->set($key, $value, SettingScope::global(), 'A test needs this value');
    }

    /** What a guest types about an account, true for $user unless overridden. @return array<string, string> */
    public static function form(User $user, array $override = []): array
    {
        $person = DB::table('persons')->where('user_id', $user->id)->first();

        return array_replace([
            'old_phone' => (string) $user->phone_enc,
            'name' => (string) $person?->display_name,
            'birth_date' => substr((string) $person?->birth_date, 0, 10),
            'evidence_kind' => 'nid_photo',
        ], $override);
    }

    /** A guest's submit with a photo, on the API (the ticket in the body) or the web (the ticket in the session). */
    public static function submit(string $side, ?string $ticket, array $fields, ?UploadedFile $evidence = null): TestResponse
    {
        $evidence ??= self::photo();
        if ($side === 'web' && is_string($fields['birth_date'] ?? null)) {
            // The web types DD/MM/YYYY, as on every form with a birth date.
            $fields['birth_date'] = (string) preg_replace('/^(\d{4})-(\d{2})-(\d{2})$/', '$3/$2/$1', $fields['birth_date']);
        }

        return test()->post(self::base($side), array_filter(['ticket' => $ticket], is_string(...)) + $fields + ['evidence' => $evidence],
            ['Accept' => 'application/json', 'Accept-Language' => 'en']);
    }

    public static function photo(?string $bytes = null, string $name = 'nid.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes ?? CmsFixtures::jpeg(320, 200, CmsFixtures::exifWithLocation('GPS 22.1500N 90.1200E')));
    }

    /** An open support request of $user made by the real guest path, old enough to be approved (CR-33); its row. */
    public static function request(User $user, ?string $new = null, array $form = [], int $hoursAgo = 72): PhoneChangeRequest
    {
        $new ??= FlowsFixtures::phone();
        self::submit('api', self::ticket($new), self::form($user, $form))->assertStatus(202);

        $request = PhoneChangeRequest::query()->where('user_id', $user->id)->where('method', 'support_check')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
        self::age($request->id, $hoursAgo);

        return $request->refresh();
    }

    /** Makes everything that began with the request $hours older: the row, the warning to the owner and their link. */
    public static function age(string $requestId, int $hours): void
    {
        DB::update('UPDATE phone_change_requests SET created_at = created_at - make_interval(hours => ?), owner_warned_at = owner_warned_at - make_interval(hours => ?) WHERE id = ?', [$hours, $hours, $requestId]);
        DB::update("UPDATE auth_tickets SET created_at = created_at - make_interval(hours => ?), expires_at = expires_at - make_interval(hours => ?)
            WHERE kind = 'move_objection' AND user_id = (SELECT user_id FROM phone_change_requests WHERE id = ?)", [$hours, $hours, $requestId]);
    }

    /** $checker checks the request by the real Action: the face matched, and the old number said $answer. */
    public static function check(User $checker, string $requestId, string $note = 'Video call at noon', string $reason = 'Checked', string $answer = 'knows'): void
    {
        app(CheckSupportNumberMove::class)->handle($checker, $requestId, $note, $reason, $answer, true);
    }

    /** $approver approves the request by the real Action, having seen its check of now. */
    public static function approve(User $approver, string $requestId, string $reason = 'All in order'): void
    {
        app(ApproveSupportNumberMove::class)->handle($approver, $requestId, $reason, CarbonImmutable::parse(self::checkedAt($requestId)));
    }

    /** The form of a check with both calls made (H-3), $fields over it. @return array<string, mixed> */
    public static function checked(array $fields = []): array
    {
        return $fields + ['note' => 'Video call at noon', 'reason' => 'Checked', 'face_matched' => true, 'old_number_answer' => 'knows'];
    }

    /** The form of an approval of $request as its page of now sends it. @return array<string, mixed> */
    public static function approval(PhoneChangeRequest $request, string $reason = 'All in order'): array
    {
        return ['reason' => $reason, 'checked_at' => self::checkedAt($request->id)];
    }

    /** The time of the check as the page gives it; now for a request nobody checked. */
    private static function checkedAt(string $requestId): string
    {
        $at = PhoneChangeRequest::query()->findOrFail($requestId)->checked_at ?? app(Clock::class)->now();

        return DhakaTime::toDhaka($at)->format('Y-m-d\TH:i:s.uP');
    }

    /** $user left its number of now for $new, $ago ago, by a move of this kind; the completed row. */
    public static function moved(User $user, string $new, string $method = 'support_check', string $ago = '1 hour'): PhoneChangeRequest
    {
        $row = PhoneChangeRequest::factory()->when($method === 'support_check', fn ($factory) => $factory->support())->create([
            'user_id' => $user->id, 'status' => 'verified', 'method' => $method,
            'old_phone_hash' => $user->phone_hash, 'new_phone_hash' => BlindIndex::of(BlindIndex::PHONE, $new),
            'checked_by' => AccessFixtures::staff(['OPS'], 'First Checker')->id, 'approved_by' => AccessFixtures::staff(['OPS'], 'First Approver')->id,
            'check_note' => 'The first call',
        ] + self::facts());
        $row->forceFill(['status' => 'completed', 'completed_at' => app(Clock::class)->now()->sub($ago), 'new_phone_enc' => null])->save();
        $user->forceFill(['phone_enc' => $new, 'phone_hash' => BlindIndex::of(BlindIndex::PHONE, $new)])->save();

        return $row->refresh();
    }

    /** Presses the link to lock the account that the number of $phoneHash got after a move. */
    public static function freeze(User $user, string $phoneHash): void
    {
        $link = app(IssueTicket::class)->handle(TicketKind::Freeze, Surface::PatientWeb, $phoneHash, 'patient', $user->id)->ticket;
        app(FreezeFromLink::class)->handle($link);
        $user->refresh();
    }

    /** $user was moved away from $old by this kind of move, and the link that $old got locked the account; the move. */
    public static function wrongMove(User $user, string $method = 'support_check', string $ago = '1 hour'): PhoneChangeRequest
    {
        $old = (string) $user->phone_hash;
        $move = self::moved($user, FlowsFixtures::phone(), $method, $ago);
        self::freeze($user, $old);

        return $move;
    }

    /** The holder of $old asks for the account back by the real guest path. */
    public static function wayBack(User $user, string $old, array $form = []): TestResponse
    {
        return self::submit('api', self::ticket($old), self::form($user, $form + ['old_phone' => $old]))->assertStatus(202);
    }

    /** What a check leaves on the row, for a row a test writes itself. @return array<string, mixed> */
    public static function facts(): array
    {
        return ['face_matched' => true, 'old_number_answer' => 'knows', 'checked_at' => app(Clock::class)->now()];
    }

    /** What a caller sees: status, body, and every header but the ones that differ per request by nature. */
    public static function seen(TestResponse $answer): array
    {
        $headers = collect($answer->headers->all())->except(['date', 'set-cookie', 'x-request-id', 'x-ratelimit-remaining'])->all();
        ksort($headers);

        return [$answer->status(), $answer->getContent(), $headers];
    }
}
