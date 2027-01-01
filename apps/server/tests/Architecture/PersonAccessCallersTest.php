<?php

declare(strict_types=1);

use Tests\Architecture\Support\SourceScan;

/*
 * plan-WP-24 decision 23: a health worker beside a patient has a basis of their own, `assisted`. Every page of a patient asks
 * PersonGuard, and that says no to it. Whoever asks PersonAccess itself gets it as an answer and has to do something with it, so each of
 * them stands here with what it does. A new caller, or one more question in an old one, turns this test red: read what the code does with
 * PersonBasis::Assisted, then write it down here. "Not null, so yes" is almost always wrong.
 */

/** File => [how many questions, what becomes of Assisted]. Scope::Manage, ActFor, ConsultOnBehalf and the two of a record out of use never give it. */
const PERSON_ACCESS_CALLERS = [
    'Accounts/Actions/Consent/GiveConsultConsent.php' => [2, 'the scope never gives it'],
    'Accounts/Actions/Consent/HearConsultConsent.php' => [4, 'the scope never gives it'],
    'Accounts/Actions/Consent/RecordConsent.php' => [2, 'the scope never gives it, and only the bases named there pass'],
    'Accounts/Actions/Family/AddDependant.php' => [1, 'the scope never gives it'],
    'Accounts/Actions/Family/RestoreDependant.php' => [1, 'the scope never gives it'],
    'Accounts/Actions/Invitations/AcceptInvitation.php' => [1, 'the scope never gives it'],
    'Accounts/Actions/Invitations/CancelInvitation.php' => [1, 'the scope never gives it'],
    'Accounts/Actions/Profile/AddAllergy.php' => [2, 'the scope never gives it'],
    'Accounts/Actions/Profile/AddCondition.php' => [2, 'the scope never gives it'],
    'Accounts/Actions/Profile/RemoveAllergy.php' => [1, 'the scope never gives it'],
    'Accounts/Actions/Profile/RemoveCondition.php' => [1, 'the scope never gives it'],
    'Accounts/Actions/Profile/SaveIdentity.php' => [2, 'the scope never gives it'],
    'Accounts/Actions/Profile/UpdateAllergy.php' => [1, 'the scope never gives it'],
    'Accounts/Actions/Profile/UpdateCondition.php' => [1, 'the scope never gives it'],
    'Accounts/Http/Controllers/Web/ProfileController.php' => [1, 'the scope never gives it'],
    'Accounts/Http/Resources/PersonResource.php' => [3, 'the scopes (manage, prescriptions, consults) never give it'],
    'Accounts/Support/DataRequests.php' => [6, 'the scopes never give it'],
    'Accounts/Support/HelpedPeople.php' => [2, 'no: a child counts only when the holder of the number is its family manager, and the login asked about is the holder, never the worker'],
    'Accounts/Support/PersonSide.php' => [2, 'no: only own, family manager and caregiver are the side of a patient'],
    'Accounts/Support/PrivacyFilter.php' => [1, 'sees everything but what is hidden, never the hidden itself'],
    'Accounts/Support/SeenPeople.php' => [5, 'hidden items stay hidden; has() says yes, for the name in a notice about somebody they help now'],
    'Accounts/Support/WhoToCall.php' => [1, 'no: only a family manager or a caregiver is called for a patient'],
    'Booking/Http/Support/BookingParts.php' => [2, 'no: only the bases named there pay or learn who reads the form'],
    'Booking/Http/Support/BookingWay.php' => [1, 'no: asks for a caregiver'],
    'Booking/Support/Assist.php' => [1, 'the one yes: the proof that a session is open now'],
    'Booking/Support/BookingAccess.php' => [6, 'no in every answer: a page of the worker asks for itself'],
    'Booking/Support/DoctorOfOwnSide.php' => [1, 'no: only a family manager or a caregiver is the own side of a doctor'],
    'Payments/Http/Controllers/Patient/DuesController.php' => [1, 'never comes so far: QuoteCheckout asks OwnDues before'],
    'Payments/Support/OwnDues.php' => [1, 'no, by name'],
    'Support/Support/ReviewSide.php' => [1, 'no: only the bases named there give a review'],
    'Vault/Support/NoticedShares.php' => [1, 'no: only the person and a family manager'],
];

/** @return array<string, int> file under app/Modules => how often it asks PersonAccess itself */
function personAccessQuestions(array $files): array
{
    $asked = [];
    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file);
        if (str_ends_with($path, '/Accounts/Support/PersonAccess.php') || str_ends_with($path, '/Accounts/Support/PersonGuard.php')) {
            continue;
        }
        $code = php_strip_whitespace($file);
        preg_match_all('/\bPersonAccess \$(\w+)/', $code, $names);
        // The container hands it out too: app(PersonAccess::class)->basis(...), also kept in a variable first.
        preg_match_all('/\$(\w+)\s*=\s*[^;]*\bPersonAccess::class/', $code, $kept);
        $of = array_map(fn (string $name): string => '\$(?:this\??->)?'.$name, array_unique([...$names[1], ...$kept[1]]));
        $of[] = 'PersonAccess::class\)';
        $count = preg_match_all('/(?:'.implode('|', $of).')\s*\??->(?:basis|allows|anyBasis|authorize)\(/', $code);
        if ($count > 0) {
            $asked[(string) preg_replace('~^.*/app/Modules/~', '', $path)] = $count;
        }
    }
    ksort($asked);

    return $asked;
}

it('knows everybody who asks PersonAccess itself, and what they do with a health worker', function (): void {
    $known = array_map(fn (array $row): int => $row[0], PERSON_ACCESS_CALLERS);
    ksort($known);

    expect(personAccessQuestions(SourceScan::appFiles()))->toBe($known);
    foreach (PERSON_ACCESS_CALLERS as $file => [, $what]) {
        expect(strlen($what))->toBeGreaterThan(10, $file);
    }
});

it('finds a question however the class came there', function (string $code, int $questions): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'who');
    try {
        file_put_contents($file, "<?php\n{$code}");
        expect(array_sum(personAccessQuestions([$file])))->toBe($questions);
    } finally {
        unlink($file);
    }
})->with([
    'a property' => ['class A { public function __construct(private readonly PersonAccess $people) {} function b() { return $this->people->basis($u, $p, $s); } }', 1],
    'a parameter' => ['function a(PersonAccess $access) { return $access->anyBasis($u, $p) ?? $access->allows(...); }', 2],
    'the container' => ['function a() { return app(PersonAccess::class)->authorize($u, $p, $s); }', 1],
    'the container, kept first' => ['function a() { $x = app(PersonAccess::class); return $x->basis($u, $p, $s); }', 1],
    'over two lines' => ["function a(PersonAccess \$access) { return \$access\n    ->basis(\$u, \$p, \$s); }", 1],
    'another class' => ['function a(VaultAccess $access) { return $access->basis($u, $p, $s); }', 0],
    'a comment' => ['function a(PersonAccess $access) { /* $access->basis($u) */ return 1; }', 0],
]);
