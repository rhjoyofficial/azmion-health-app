<?php

declare(strict_types=1);

use App\Core\Auth\BasePolicy;
use App\Core\Database\ModuleRecord;
use App\Core\Health\HealthCheck;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Pest\Arch\Repositories\ObjectsRepository;
use Tests\Architecture\Support\SourceScan;

/*
 * Layer and hygiene rules (NFR-11). More rules join as modules arrive (WP-02 onward):
 * a module may use another module only through its public Actions or Events.
 */

/*
 * Pest keeps the parsed code of every namespace a rule asked for until the process ends: with all modules that is more
 * than the 1 GB a test process has. No rule needs it from the rule before.
 */
afterEach(function (): void {
    (new ReflectionProperty(ObjectsRepository::class, 'instance'))->setValue(null, null);
});

arch('no debugging calls are left in the code')
    ->expect(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'die', 'exit'])
    ->not->toBeUsed();

arch('env() is read only inside config files')
    ->expect('env')
    ->not->toBeUsedIn('App');

arch('shared building blocks never depend on feature modules')
    ->expect('App\Core')
    ->not->toUse('App\Modules');

arch('our own code uses strict types')
    ->expect('App')
    ->toUseStrictTypes();

/*
 * Core kit rules (WP-02). Each was proven by a planted violation that failed this file (verify-WP-02.md).
 */

arch('every Core class is final; only BasePolicy is a base for module policies')
    ->expect('App\Core')
    ->classes()
    ->toBeFinal()
    ->ignoring(BasePolicy::class);

arch('only the ledger uses the ledger models')
    ->expect('App\Core\Ledger\Models')
    ->toOnlyBeUsedIn(['App\Core\Ledger', 'Database\Seeders\Core']);

arch('only the audit tool uses the audit models')
    ->expect('App\Core\Audit\Models')
    ->toOnlyBeUsedIn('App\Core\Audit');

test('only the Clock reads the time: no now(), today(), time(), date() or Carbon::now() outside App\Core\Time', function (): void {
    $files = SourceScan::appFiles(skipDirs: ['Core/Time']);
    // Matched after each file's `use` imports, so an alias (`use Carbon\CarbonImmutable as Clk`) is still caught.
    $timeClasses = ['Carbon', 'CarbonImmutable', 'Date', 'DateTime', 'DateTimeImmutable'];
    // hrtime() stays allowed: it is a monotonic counter, not the time.
    $timeFunctions = ['now', 'today', 'time', 'date', 'gmdate', 'mktime', 'gmmktime', 'microtime', 'strtotime',
        'date_create', 'date_create_immutable', 'getdate', 'localtime', 'gettimeofday', 'idate', 'strftime', 'gmstrftime'];

    // One list, so a failure names every door at once.
    expect([
        ...SourceScan::globalCalls($files, $timeFunctions),
        // call_user_func('now'): the same functions handed over by name.
        ...SourceScan::callbackCalls($files, $timeFunctions),
        // createFromFormat('Y-m-d', $s) fills the missing fields from now; a format with `!` or `|` does not.
        ...SourceScan::nowFormats($files, $timeClasses, ['createfromformat'], ['date_create_from_format', 'date_create_immutable_from_format']),
        // These always read the clock: createFromDate/createFromTime fill the missing half from now.
        ...SourceScan::staticCalls($files, $timeClasses, ['now', 'today', 'tomorrow', 'yesterday', 'createmidnightdate', 'createfromtime', 'createfromdate']),
        // new DateTime(), new Carbon('now'): the current time by another door.
        ...SourceScan::nowConstructions($files, ['Carbon', 'CarbonImmutable', 'DateTime', 'DateTimeImmutable']),
        // These read the clock only with no argument, null or a relative string: Carbon::create(), Carbon::parse('+1 day').
        ...SourceScan::nowParses($files, $timeClasses, ['parse', 'make', 'create', 'createfromtimestamp', 'createfromtimestamputc', 'createfromtimestampms']),
        // $_SERVER['REQUEST_TIME'], request()->server('REQUEST_TIME_FLOAT').
        ...SourceScan::literals($files, ['REQUEST_TIME', 'REQUEST_TIME_FLOAT']),
    ])->toBe([]);
});

test('money code never uses floating point or float rounding', function (): void {
    $money = array_values(array_filter(SourceScan::appFiles(), fn (string $path): bool => (bool) preg_match('#/app/Core/(Money|Ledger)/#', str_replace('\\', '/', $path))));

    expect($money)->not->toBe([])
        ->and([
            ...SourceScan::floatUse($money),
            ...SourceScan::globalCalls($money, ['round', 'floor', 'ceil', 'floatval', 'doubleval', 'settype', 'fdiv', 'fmod', 'fpow', 'sqrt',
                'number_format', 'pow', 'log', 'log10', 'log1p', 'exp', 'expm1', 'pi']),
            // M_PI, M_E, INF, NAN, PHP_FLOAT_EPSILON: float constants.
            ...SourceScan::floatConstants($money),
            // `/` and `**` give a float: money divides with intdiv() only.
            ...SourceScan::divisionUse($money),
            // `$taka * '0.5'`: PHP turns a fractional numeric string into a float.
            ...SourceScan::fractionalStringMath($money),
        ])->toBe([]);
});

test('only the ledger names the ledger tables, only the audit tool names audit_logs and audit_seals', function (): void {
    $notLedger = SourceScan::appFiles(skipDirs: ['Core/Ledger']);
    $notAudit = SourceScan::appFiles(skipDirs: ['Core/Audit']);

    expect(SourceScan::tableMentions($notLedger, ['ledger_accounts', 'journal_entries', 'journal_lines', 'ledger_balances']))->toBe([])
        ->and(SourceScan::tableMentions($notAudit, ['audit_logs', 'audit_seals']))->toBe([]);
});

arch('every health check follows the contract and cannot be extended')
    ->expect('App\Core\Health\Checks')
    ->toImplement(HealthCheck::class)
    ->toBeFinal();

arch('controllers stay thin: no direct database queries')
    ->expect('App\Http\Controllers')
    ->not->toUse('Illuminate\Support\Facades\DB');

// The bank SSLCommerz signs its notices with md5 and with nothing else, so one class needs it. That signature is only a filter against noise,
// never the proof of a payment. ignoring() takes the class out of the whole preset, so the two rules below close the door again beside it.
arch()->preset()->security()->ignoring('App\Modules\Payments\Gateway\SslCommerzSign');

arch('the class with md5 uses nothing else of the security preset')
    ->expect('App\Modules\Payments\Gateway\SslCommerzSign')
    ->not->toUse(['sha1', 'uniqid', 'rand', 'mt_rand', 'tempnam', 'str_shuffle', 'shuffle', 'array_rand', 'eval', 'exec', 'shell_exec', 'system',
        'passthru', 'create_function', 'unserialize', 'extract', 'mb_parse_str', 'dl', 'assert']);

arch('md5 stands in no other class')
    ->expect('App')
    ->not->toUse('md5')
    ->ignoring('App\Modules\Payments\Gateway\SslCommerzSign');

/*
 * Module model rules (WP-03, plan-WP-03 "Architecture rules"). Each was proven by a planted violation (verify-WP-03.md).
 */

/** @return list<class-string> every class in app/Modules/<Module>/Models */
function archModuleModelClasses(): array
{
    $classes = [];
    foreach (glob(dirname(__DIR__, 2).'/app/Modules/*/Models/*.php') ?: [] as $file) {
        $module = basename(dirname($file, 2));
        /** @var class-string $class */
        $class = "App\\Modules\\{$module}\\Models\\".basename($file, '.php');
        $classes[] = $class;
    }

    return $classes;
}

test('every module model is a final Eloquent model that uses ModuleRecord (uuid key, deny-by-default visibility)', function (): void {
    $problems = [];
    foreach (archModuleModelClasses() as $class) {
        $reflection = new ReflectionClass($class);
        $isPivot = $reflection->isSubclassOf(Pivot::class);
        if (! $reflection->isFinal()) {
            $problems[] = "{$class}: not final";
        }
        if (! $reflection->isSubclassOf(Model::class)) {
            $problems[] = "{$class}: not an Eloquent model";
        }
        // A pivot of a composite-key table has no id, so it cannot have a public uuid.
        if (! $isPivot && ! in_array(ModuleRecord::class, class_uses_recursive($class), true)) {
            $problems[] = "{$class}: does not use ModuleRecord";
        }
    }

    expect(archModuleModelClasses())->not->toBe([])
        ->and($problems)->toBe([]);
});

// A module reaches another module only through its Actions or Events, never its models (spec/01 section 3).
foreach (glob(dirname(__DIR__, 2).'/app/Modules/*/Models') ?: [] as $modelsDir) {
    $module = basename(dirname($modelsDir));
    arch("only the {$module} module uses its own models")
        ->expect("App\\Modules\\{$module}\\Models")
        ->toOnlyBeUsedIn(["App\\Modules\\{$module}", 'Database\Factories', 'Database\Seeders', 'Database\Sample']);
}

// spec/02 M14 data direction (FR-BNC-03, plan-WP-05 decision 28): perks read only what they are given; the Perks
// module never reaches into a patient's account, bookings, calls, prescriptions or vault. Proven by a planted violation.
// SectionPart is the paper form of the export of one's own data; it holds nothing of an account (WP-14a).
arch('the Perks module never uses the Accounts, Booking, Calls, Prescriptions or Vault modules')
    ->expect('App\\Modules\\Perks')
    ->not->toUse(['App\\Modules\\Accounts', 'App\\Modules\\Booking', 'App\\Modules\\Calls', 'App\\Modules\\Prescriptions', 'App\\Modules\\Vault'])
    ->ignoring('App\\Modules\\Accounts\\Support\\Sections\\SectionPart');

test('only Core\Crypto and Core\Audit compute HMACs (blind indexes and audit hashes have their own keys)', function (): void {
    $files = SourceScan::appFiles(skipDirs: ['Core/Crypto', 'Core/Audit']);

    expect([
        ...SourceScan::globalCalls($files, ['hash_hmac', 'hash_hmac_file']),
        ...SourceScan::callbackCalls($files, ['hash_hmac', 'hash_hmac_file']),
    ])->toBe([]);
});

/*
 * Sign-in rules (plan-WP-07 decision 26, R9, R10). Method calls are invisible to Pest arch rules, so these read the
 * source. Each allowed place is named with its reason; a new place fails the test until it is added here on purpose.
 */

/**
 * The hits of $found minus the allowed (file, call) pairs. $found lines look like "app/X.php:12 ->login()".
 *
 * @param  list<string>  $found
 * @param  array<string, list<string>>  $allowed  file => calls allowed there, e.g. '->login()', 'Auth::login()'
 * @return list<string>
 */
function archSignInNotAllowed(array $found, array $allowed): array
{
    return array_values(array_filter($found, function (string $hit) use ($allowed): bool {
        [$where, $call] = explode(' ', $hit, 2);
        $file = (string) preg_replace('/:\d+$/', '', $where);

        return ! in_array(strtolower($call), array_map('strtolower', $allowed[$file] ?? []), true);
    }));
}

test('only SignInFlow signs in and issues tokens; only StepUp regenerates besides it; only SignOut signs out (R10)', function (): void {
    $files = SourceScan::appFiles();
    $methods = ['login', 'loginusingid', 'onceusingid', 'once', 'setuser', 'createtoken', 'regenerate', 'migrate', 'invalidate', 'logout'];
    $allowed = [
        // The one sign-in state machine (decision 26): the web login on a regenerated session id, and the app token.
        'app/Modules/Foundation/SignIn/SignInFlow.php' => ['->login()', '->regenerate()', '->createToken()'],
        // Not a guard call: `app(SignInFlow::class)->logIn(...)`, the web finish handing over to the flow's own logIn().
        'app/Modules/Foundation/Http/AuthPages.php' => ['->logIn()'],
        // A step-up regenerates the session id (R10, StepUpTest), it signs nobody in.
        'app/Modules/Foundation/Actions/StepUp.php' => ['->regenerate()'],
        // Sign-out ends the web session (decision 22).
        'app/Modules/Foundation/SignIn/SignOut.php' => ['->logout()', '->invalidate()'],
    ];

    expect(archSignInNotAllowed([
        ...SourceScan::methodCalls($files, $methods),
        ...SourceScan::staticCalls($files, ['Auth'], $methods),
    ], $allowed))->toBe([]);
});

test('no Hash::make, password_hash, bcrypt or crypt outside PinHasher and the sample data (PINs are argon2id with a pepper, decision 11)', function (): void {
    $files = SourceScan::serverFiles(['app', 'database', 'routes', 'config'], ['database/sample', 'database/migrations']);
    $allowed = [
        // The one PIN hasher (argon2id over the peppered PIN, B11).
        'app/Modules/Foundation/Support/PinHasher.php' => ['Hash::driver()'],
        // Factories: test rows only, never run by the app; their hashed values are never checked against a real code.
        'database/factories/Accounts/CaregiverLinkFactory.php' => ['Hash::make()'],
        'database/factories/Foundation/OtpCodeFactory.php' => ['Hash::make()'],
    ];

    expect(archSignInNotAllowed([
        ...SourceScan::staticCalls($files, ['Hash'], ['make', 'driver', 'check', 'needsrehash', 'info', 'setrounds']),
        ...SourceScan::globalCalls($files, ['password_hash', 'password_verify', 'bcrypt', 'crypt']),
        ...SourceScan::callbackCalls($files, ['password_hash', 'password_verify', 'bcrypt', 'crypt']),
    ], $allowed))->toBe([]);
});

// R9: Foundation asks Accounts through the Core contract SignInGates, never by importing it.
arch('the Foundation module never uses the Accounts module')
    ->expect('App\\Modules\\Foundation')
    ->not->toUse('App\\Modules\\Accounts');

// R9 (part): Accounts never reaches into Foundation's jobs, listeners, policies or middleware (models: the rule above).
arch('the Accounts module never uses Foundation jobs, listeners, policies or middleware')
    ->expect('App\\Modules\\Accounts')
    ->not->toUse(['App\\Modules\\Foundation\\Jobs', 'App\\Modules\\Foundation\\Listeners', 'App\\Modules\\Foundation\\Policies', 'App\\Modules\\Foundation\\Http\\Middleware']);

/*
 * Shared base of WP-08 and WP-09 (plan-WP-08 decision 3 and review R2, plan-WP-09 "Shared base" piece 1): the Core
 * question "may this user act for this person" always says for what. A caregiver who was given only "pay" must not
 * pass a booking Policy, so no code may ask without a scope, or with an empty or wildcard one. PHP itself refuses a
 * call with two arguments only when it runs; this reads the source, so the test run refuses it first.
 */

test('the scope rule finds every planted scope-less "acting for" call, and only those', function (): void {
    $fixture = dirname(__DIR__).'/Fixtures/Architecture/ScopelessActingFor.php';
    $planted = [];
    foreach (file($fixture) ?: [] as $index => $line) {
        if (str_contains($line, '// BAD')) {
            $planted[] = $index + 1;
        }
    }

    $reported = array_map(
        fn (string $hit): int => (int) (preg_match('/:(\d+) ->/', $hit, $match) === 1 ? $match[1] : 0),
        SourceScan::actingForWithoutScope([$fixture]),
    );

    expect($planted)->toHaveCount(13)
        ->and($reported)->toBe($planted);
});

test('nobody asks "acting for" without a scope: actingFor() and actsFor() always name one, never empty or a wildcard (R2)', function (): void {
    $files = SourceScan::appFiles();

    expect([
        ...SourceScan::actingForWithoutScope($files),
        // call_user_func([$policy, 'actingFor'], ...): the same question handed over by name.
        ...SourceScan::literals($files, ['actingFor', 'actsFor']),
    ])->toBe([]);
});

/*
 * plan-WP-09 step 4 (Files, Architecture/RulesTest.php; decisions 24, 29, 55). Each rule below was first shown failing
 * on a planted violation (wp09-scratch/out/S4-arch-*.txt) and the plant removed.
 */

/**
 * Files outside Admin and the base's reader that still read `areas` directly, each with its owner. The list can only
 * shrink: WP-08 step 1 moved both of its files (ConsentPages, SignUpDetailsRequest) to AreaTree and deleted their lines
 * (decision 24; D-0a: SignUpController reads through ConsentPages, so it needs no line).
 */
const ARCH_AREAS_READ_EXCEPTIONS = [];

/** @return list<string> the files of $hits ("path:line ..."), each once */
function archHitFiles(array $hits): array
{
    return array_values(array_unique(array_map(fn (string $hit): string => (string) preg_replace('/:\d+ .*$/', '', $hit), $hits)));
}

test('no module reads the areas table except Admin and the base reader PlainAreaTree: the rest go through AreaTree (decision 24)', function (): void {
    $reads = SourceScan::tableReads(SourceScan::appFiles(skipDirs: ['Core/Areas', 'Modules/Admin']), 'areas');

    expect(array_values(array_diff(archHitFiles($reads), array_keys(ARCH_AREAS_READ_EXCEPTIONS))))->toBe([]);
});

test('every named areas exception still reads the table, so a moved file leaves the list (the list only shrinks)', function (): void {
    // The list is empty since WP-08 step 1; this keeps the test asserting something while it is.
    expect(ARCH_AREAS_READ_EXCEPTIONS)->toBeArray();
    foreach (array_keys(ARCH_AREAS_READ_EXCEPTIONS) as $file) {
        $path = dirname(__DIR__, 2).'/'.$file;
        expect(is_file($path))->toBeTrue("{$file} is gone: delete its line")
            ->and(SourceScan::tableReads([$path], 'areas'))->not->toBe([], "{$file} reads areas no more: delete its line");
    }
});

// Factories make test rows (a partner or a hospital needs an upazila); they are no reader of the running app.
arch('only the Admin module uses the Area model; other code reads areas through AreaTree (decision 24)')
    ->expect('App\\Modules\\Admin\\Models\\Area')
    ->toOnlyBeUsedIn(['App\\Modules\\Admin', 'Database\\Factories']);

// Decision 39 and the RuleEntries contract: the Admin screens reach the rule entries only through the handlers the
// entry modules register for the Core contract (and their Actions), never by importing those modules.
arch('the Admin module never uses the entry modules Prescriptions, Support or Vault (RuleEntries handlers only)')
    ->expect('App\\Modules\\Admin')
    ->not->toUse(['App\\Modules\\Prescriptions', 'App\\Modules\\Support', 'App\\Modules\\Vault']);

test('the seed flag dorodi.permission_seed appears only in the permission seeder and its two migrations (decision 29)', function (): void {
    $allowed = ['database/migrations/2026_12_16_009020_add_role_guards.php', 'database/migrations/2026_12_31_025051_open_sample_doors_only_for_the_owner.php',
        'database/seeders/Foundation/PermissionCatalogueSeeder.php'];
    $root = dirname(__DIR__, 2);
    $named = [];
    foreach (SourceScan::serverFiles(['app', 'database', 'routes', 'config']) as $path) {
        if (str_contains((string) file_get_contents($path), 'dorodi.permission_seed')) {
            $named[] = str_replace('\\', '/', substr($path, strlen($root) + 1));
        }
    }

    expect($named)->toEqualCanonicalizing($allowed);
});

test('every module Policy extends BasePolicy, so an ability it does not define is denied (decision 55)', function (): void {
    $root = dirname(__DIR__, 2).'/app/Modules';
    $wrong = [];
    foreach (glob($root.'/*/Policies/*.php') ?: [] as $path) {
        $class = 'App\\Modules\\'.str_replace(['/', '.php'], ['\\', ''], substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', $root)) + 1));
        if (! is_subclass_of($class, BasePolicy::class)) {
            $wrong[] = $class;
        }
    }

    expect(glob($root.'/*/Policies/*.php'))->not->toBe([])
        ->and($wrong)->toBe([]);
});

/*
 * plan-WP-10 decision 6: the `locale` cookie has two writers, the server and the website's own script (the language
 * link). A browser silently drops a script write over an HttpOnly cookie of the same name, so one cookie made with
 * other flags anywhere would lock a visitor into a language. UiPreferences::localeCookie() is the one place that makes it.
 */
test('the locale cookie rule finds every planted way of making it, and only those (plan-WP-10 decision 6)', function (): void {
    $fixture = dirname(__DIR__).'/Fixtures/Architecture/LocaleCookies.php';
    $planted = [];
    foreach (file($fixture) ?: [] as $index => $line) {
        if (str_contains($line, '// BAD')) {
            $planted[] = $index + 1;
        }
    }
    $reported = array_map(
        fn (string $hit): int => (int) (preg_match('/:(\d+) makes/', $hit, $match) === 1 ? $match[1] : 0),
        SourceScan::cookiesMade([$fixture], ['locale'], ['LOCALE_COOKIE']),
    );

    expect($planted)->toHaveCount(12)
        ->and($reported)->toBe($planted);
});

test('only UiPreferences::localeCookie() makes the locale cookie (plan-WP-10 decision 6)', function (): void {
    $home = str_replace('\\', '/', dirname(__DIR__, 2)).'/app/Core/Ui/UiPreferences.php';
    $others = array_values(array_filter(SourceScan::appFiles(), fn (string $path): bool => str_replace('\\', '/', $path) !== $home));

    expect(SourceScan::cookiesMade($others, ['locale'], ['LOCALE_COOKIE']))->toBe([])
        ->and(SourceScan::cookiesMade([$home], ['locale'], ['LOCALE_COOKIE']))->toHaveCount(1);
});

/*
 * plan-WP-10 decision 9: the public website never sends a visitor where the request says. The addresses built from the
 * Host header are OutboundLinksTest's; this is the rest: back(), previous() and the Referer header.
 *
 * @param  list<string>  $files
 * @return list<string>
 */
function archRefererUse(array $files): array
{
    return [
        ...SourceScan::globalCalls($files, ['back']),
        ...SourceScan::staticCalls($files, ['Redirect'], ['back']),
        ...SourceScan::methodCalls($files, ['back', 'previous', 'previouspath']),
        ...SourceScan::literals($files, ['Referer', 'referer', 'HTTP_REFERER']),
    ];
}

test('the no-Referer rule finds every planted way, and only those (plan-WP-10 decision 9)', function (): void {
    $found = archRefererUse([dirname(__DIR__).'/Fixtures/Architecture/RefererRedirects.php']);
    $names = array_map(fn (string $hit): string => (string) preg_replace('/^.*:\d+ /', '', $hit), $found);

    expect($names)->toEqualCanonicalizing(['back()', 'Redirect::back()', '->back()', '->previous()', "'Referer'", "'HTTP_REFERER'"]);
});

test('no code of the Web module redirects back or reads the Referer (plan-WP-10 decision 9)', function (): void {
    $files = SourceScan::serverFiles(['app/Modules/Web']);

    expect(count($files))->toBeGreaterThan(10)
        ->and(archRefererUse($files))->toBe([]);
});

/*
 * plan-WP-10 decision 2: the public website holds no data of its own. It asks another module through that module's
 * Actions (ReadLiveCms, CmsImageCopies) or Events, never through its models, its support classes or its settings.
 */

/**
 * @param  list<string>  $files
 * @return list<string> "path:line Name" for each class of another module that is neither an Action nor an Event
 */
function archWebReachesInto(array $files): array
{
    $found = [];
    foreach ($files as $path) {
        foreach (PhpToken::tokenize((string) file_get_contents($path)) as $token) {
            if (! $token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }
            $parts = explode('\\', ltrim($token->text, '\\'));
            if (array_slice($parts, 0, 2) === ['App', 'Modules'] && ($parts[2] ?? '') !== 'Web'
                && ! in_array($parts[3] ?? '', ['Actions', 'Events'], true)) {
                $found[] = basename($path).":{$token->line} ".implode('\\', $parts);
            }
        }
    }

    return $found;
}

test('the rule "Web uses Actions and Events only" finds every planted use, and only those (plan-WP-10 decision 2)', function (): void {
    $fixture = dirname(__DIR__).'/Fixtures/Architecture/WebReachesModules.php';
    $planted = array_keys(array_filter(file($fixture) ?: [], fn (string $line): bool => str_contains($line, '// BAD')));
    $reported = array_map(fn (string $hit): int => (int) explode(':', explode(' ', $hit)[0])[1] - 1, archWebReachesInto([$fixture]));

    expect($planted)->toHaveCount(3)->and($reported)->toBe($planted);
});

test('the Web module reads another module through its Actions or Events only (plan-WP-10 decision 2)', function (): void {
    $files = SourceScan::serverFiles(['app/Modules/Web']);

    expect(count($files))->toBeGreaterThan(20)
        ->and(archWebReachesInto($files))->toBe([]);
});

/*
 * plan-WP-10 decisions 11 and 14: what an editor wrote reaches the head of a public page escaped. One line prints as it
 * is: the structured data, which Seo has checked to hold no "<".
 *
 * @return list<string> the unescaped prints of a Blade text, as written
 */
function archRawBladePrints(string $blade): array
{
    preg_match_all('/\{!!.*?!!\}|<\?(?:php|=).*?(?:\?>|$)/s', $blade, $match);

    return $match[0];
}

test('the views of the website print one line unescaped, the structured data (plan-WP-10 decisions 11 and 14)', function (): void {
    expect(archRawBladePrints('<b>{{ $a }}</b>{!! $b !!}<?= $c ?>'))->toBe(['{!! $b !!}', '<?= $c ?>']);

    $views = glob(dirname(__DIR__, 2).'/resources/views/site/*.blade.php') ?: [];
    $raw = array_merge(...array_map(fn (string $path): array => archRawBladePrints((string) file_get_contents($path)), $views));

    expect($views)->not->toBe([])
        ->and($raw)->toBe(["{!! \$seo['structuredData'] !!}"]);
});

/*
 * plan-WP-08 decision 3 (F0): "a person who can be shown" is written in ONE place, Person::open() and the SQL of
 * Support\SwitchedOff, so that a new state is added once. A file that filters `erased_at` by hand is named here with its
 * reason, or it fails.
 *
 * The rule is about persons. `doctors` has a column of the same name (plan-WP-11 decision 58) with a life of its own, and the
 * Doctors module reads no person by its state, so its files are left out.
 */
const ARCH_ERASED_FILTERS = [
    'app/Modules/Accounts/Support/SwitchedOff.php' => 'the one text, which Person::open() takes too',
    'app/Modules/Accounts/Support/PersonAccess.php' => 'the one class that decides, in one query with every state',
    'app/Modules/Accounts/Support/FormerFamily.php' => 'who managed a removed dependant: the person is removed on purpose',
    'app/Modules/Accounts/Support/PersonFacts.php' => 'answers about a switched-off person too (a doctor with an open alert must be able to call)',
    'app/Modules/Accounts/Actions/Family/RestoreDependant.php' => 'looks for a removed dependant',
    'app/Modules/Accounts/Support/Families.php' => 'managersOfIds() answers as managersOfId(): removed and switched-off people go on, so that basis() can judge them',
    'app/Modules/Accounts/Support/FamilyLists.php' => 'the removed dependants of the family page',
    'app/Modules/Accounts/Support/CaregiverLists.php' => 'the links to removed and to switched-off people',
    'app/Modules/Accounts/Support/FamiliesSinceMove.php' => 'takes back what a taken number did, whatever the account is now',
    'app/Modules/Accounts/Support/DataRightsLists.php' => 'the data rights page shows switched-off people with their date (F1)',
    'app/Modules/Accounts/Support/Sections/FamilySection.php' => 'the names of the family in an export',
    'app/Core/Notify/EndMessagesOf.php' => 'was the person of this message erased while it was written? It looks for erased people on purpose, and shows nobody',
    'app/Core/Notify/LateRows.php' => 'the rows that still name an erased person: it looks for erased people on purpose, and shows nobody',
    'app/Modules/Foundation/Support/EmergencyWindows.php' => 'doctors.erased_at, no person: an erased doctor has no open emergency access; Foundation may not ask Doctors',
    'app/Modules/Support/Support/LoginNames.php' => 'doctors.erased_at, the name of a doctor for our people; the name of a person is empty once they are erased',
    'app/Modules/Admin/Support/StaffNames.php' => 'doctors.erased_at, who reported an incident or has it: no person is read; Admin may not ask Support',
    'app/Modules/Payments/Support/FeeRows.php' => 'doctors.erased_at, the fee list of the doctors: no person is read',
    'app/Modules/Foundation/Backups/Replay.php' => 'who was erased and stands here again after a restore: it looks at the record itself, and shows ids only',
    'app/Core/Reports/Names.php' => 'doctors.erased_at, the names of the doctors in a report: no person is read',
    'app/Modules/Vault/Support/DutyRoster.php' => 'doctors.erased_at, the doctors on duty now: no person is read',
];

/** @return list<string> */
function archErasedFilters(array $files): array
{
    $found = [];
    foreach ($files as $path) {
        $code = '';
        foreach (PhpToken::tokenize((string) file_get_contents($path)) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? str_repeat("\n", substr_count($token->text, "\n")) : $token->text;
        }
        foreach (explode("\n", $code) as $index => $line) {
            if (preg_match('/where(Not)?Null\s*\([^()]*(\([^()]*)?erased_at|\berased_at\s+is\s+(not\s+)?null/i', $line) === 1) {
                $root = str_replace('\\', '/', dirname(__DIR__, 2)).'/';
                $found[] = str_replace([$root], '', str_replace('\\', '/', $path)).':'.($index + 1).' erased_at';
            }
        }
    }

    return $found;
}

test('the rule on hand-written person filters finds every planted one, and only those', function (): void {
    $fixture = dirname(__DIR__).'/Fixtures/Architecture/PersonStateFilters.php';
    $planted = array_keys(array_filter(file($fixture) ?: [], fn (string $line): bool => str_contains($line, '// BAD')));

    expect($planted)->toHaveCount(6)
        ->and(array_map(fn (string $hit): int => (int) preg_replace('/^.*:(\d+) .*$/', '$1', $hit) - 1, archErasedFilters([$fixture])))->toBe($planted);
});

test('no file filters persons by erased_at itself except the named ones: the rest ask Person::open() or SwitchedOff (plan-WP-08 decision 3)', function (): void {
    $files = array_filter(archHitFiles(archErasedFilters(SourceScan::appFiles())), fn (string $file): bool => ! str_starts_with($file, 'app/Modules/Doctors/'));
    expect(array_values(array_diff($files, array_keys(ARCH_ERASED_FILTERS))))->toBe([]);
    foreach (array_keys(ARCH_ERASED_FILTERS) as $file) {
        expect(archErasedFilters([dirname(__DIR__, 2).'/'.$file]))->not->toBe([], "{$file} filters erased_at no more: delete its line");
    }
});

/*
 * plan-WP-08 decision 3 and Interfaces 20: PersonFacts answers without asking who reads, so each of its methods names
 * the files that may call it. The danger check counts the age, the desk of the alerts shows whose value it is and whom to call (WP-18b, decision 32); the page of a call (WP-16) shows a doctor age and sex,
 * the page of a partner (WP-22) shows a lab name, age and sex for an order that was sent to it,
 * the pages of an open session (WP-24c) show the health worker name, age and sex, after HelpSessions has proved the session.
 */
const ARCH_FACTS_CALLERS = [
    'forDuty' => ['app/Modules/Vault/Actions/Alerts/ShowAlertPhone.php', 'app/Modules/Vault/Actions/Alerts/ShowDutyAlert.php'],
    'birthDate' => ['app/Modules/Vault/Actions/Values/RecordObservations.php'],
    'forCall' => ['app/Modules/Booking/Http/Support/HelpPages.php', 'app/Modules/Calls/Http/Support/CallPage.php', 'app/Modules/Services/Support/PatientOfOrder.php'],
];

test('PersonFacts is called only by the files named for each method', function (string $method, string $mark): void {
    $fixture = dirname(__DIR__).'/Fixtures/Architecture/PersonFactsCalls.php';
    $planted = array_keys(array_filter(file($fixture) ?: [], fn (string $line): bool => str_contains($line, "// {$mark}")));
    $lines = array_map(fn (string $hit): int => (int) preg_replace('/^.*:(\d+) .*$/', '$1', $hit) - 1, SourceScan::methodCalls([$fixture], [strtolower($method)]));

    expect($planted)->toHaveCount(1)
        ->and($lines)->toBe($planted)
        ->and(method_exists('App\Modules\Accounts\Support\PersonFacts', $method))->toBeTrue()
        ->and(array_values(array_diff(archHitFiles(SourceScan::methodCalls(SourceScan::appFiles(), [strtolower($method)])), ARCH_FACTS_CALLERS[$method])))->toBe([]);
})->with([['forDuty', 'DUTY'], ['birthDate', 'BIRTH'], ['forCall', 'CONSULT']]);

// plan-WP-08 decision 33: a run that names a person may tombstone that person's login, so only EraseAccount makes one.
/** @return list<string> "path:line person" for each `new ErasureRun(...)` with its fifth argument, written by place or by name */
function archRunsNamingAPerson(array $files): array
{
    $found = [];
    foreach ($files as $path) {
        $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($path)), fn (PhpToken $token): bool => ! $token->isIgnorable()));
        foreach ($tokens as $i => $token) {
            if (! $token->is(T_NEW) || preg_match('/(^|\\\\)ErasureRun$/', $tokens[$i + 1]->text ?? '') !== 1 || ($tokens[$i + 2]->text ?? '') !== '(') {
                continue;
            }
            [$depth, $arguments, $empty, $named] = [0, 0, true, false];
            for ($at = $i + 2; isset($tokens[$at]); $at++) {
                $text = $tokens[$at]->text;
                $depth += in_array($text, ['(', '[', '{'], true) ? 1 : (in_array($text, [')', ']', '}'], true) ? -1 : 0);
                if ($depth === 0) {
                    break;
                }
                $named = $named || ($depth === 1 && ($text === '...' || ($text === 'personId' && ($tokens[$at + 1]->text ?? '') === ':')));
                if ($at > $i + 2 && $empty) {
                    [$arguments, $empty] = [$arguments + 1, false];
                }
                $empty = $empty || ($depth === 1 && $text === ',');
            }
            if ($named || $arguments > 4) {
                $root = str_replace('\\', '/', dirname(__DIR__, 2)).'/';
                $found[] = str_replace($root, '', str_replace('\\', '/', $path)).':'.$token->line.' person';
            }
        }
    }

    return $found;
}

test('only EraseAccount builds an erasure run that names a person', function (): void {
    $fixture = dirname(__DIR__).'/Fixtures/Architecture/ErasureRunsWithPerson.php';
    $planted = array_keys(array_filter(file($fixture) ?: [], fn (string $line): bool => str_contains($line, '// BAD')));

    expect($planted)->toHaveCount(3)
        ->and(array_map(fn (string $hit): int => (int) preg_replace('/^.*:(\d+) .*$/', '$1', $hit) - 1, archRunsNamingAPerson([$fixture])))->toBe($planted)
        ->and(array_values(array_diff(archHitFiles(archRunsNamingAPerson(SourceScan::appFiles())), ['app/Modules/Accounts/Actions/DataRights/EraseAccount.php',
            // The same erasure once more, after a restore from a copy (plan-WP-25 decision 14).
            'app/Modules/Accounts/Actions/DataRights/EraseAgain.php'])))->toBe([]);
});
