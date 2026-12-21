<?php

declare(strict_types=1);

use App\Core\RuleSets\Models\RuleSet;
use App\Core\RuleSets\RuleSetImportFailed;
use App\Core\RuleSets\RuleSetKind;
use App\Core\RuleSets\RuleSetService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\RuleDataFixtures;
use Tests\Support\RuleSetFixtures;

/*
 * Loading a draft from a CSV file (plan-WP-09 decision 20, AD-25 "import errors per line"): UTF-8 (a BOM is
 * stripped), comma separated, a header row naming the kind's columns, at most 1 MB and 5,000 lines, into a draft only,
 * all or nothing. The file REPLACES the draft's entries (the delete and the insert in one transaction). Every line is
 * checked with the kind's rules first, a line that is not valid UTF-8 included; any problem lists line numbers (the
 * header is line 1) and messages, the first 100, and writes nothing. One summary audit row per import, never one per
 * entry. Cells are text: nothing is evaluated, and a cell starting with = + - @ is stored as typed. The page posts the
 * file with the confirm of the replace, on the `upload` limiter.
 */

const RULE_SET_IMPORT_HELPLINES = ['name_en', 'name_bn', 'number', 'scope', 'area_code', 'available'];

beforeEach(function (): void {
    RuleDataFixtures::boot();
    RuleDataFixtures::medicine('paracetamol');
    RuleDataFixtures::medicine('amoxicillin');
    RuleDataFixtures::signIn(RuleDataFixtures::staff(['ML']), stepUp: true);
    $this->rules = app(RuleSetService::class);
    $this->draft = fn (RuleSetKind $kind): RuleSet => RuleSet::query()->findOrFail(RuleSetFixtures::draft($kind));

    // A CSV file as a spreadsheet writes it (fputcsv quoting), lines ending in \n.
    $this->csv = function (array $header, array $lines): string {
        $stream = fopen('php://memory', 'w+');
        fputcsv($stream, $header, escape: '');
        foreach ($lines as $line) {
            fputcsv($stream, $line, escape: '');
        }
        rewind($stream);

        return (string) stream_get_contents($stream);
    };

    // The import's refusal (the test fails when the import passes).
    $this->failure = function (RuleSet $draft, string $contents): RuleSetImportFailed {
        try {
            $this->rules->import($draft, $contents);
        } catch (RuleSetImportFailed $failed) {
            return $failed;
        }

        throw new RuntimeException('the import passed');
    };
});

it('replaces the entries of the draft with the lines of the file, and writes one summary audit row', function (): void {
    $draft = ($this->draft)(RuleSetKind::Helplines);
    RuleSetFixtures::entry(RuleSetKind::Helplines, $draft->id, ['name_en' => 'Old row one']);
    RuleSetFixtures::entry(RuleSetKind::Helplines, $draft->id, ['name_en' => 'Old row two']);
    $file = ($this->csv)(RULE_SET_IMPORT_HELPLINES, [
        ['National emergency', 'জাতীয় জরুরি সেবা', '999', 'national', '', '24/7'],
        ['Health helpline', 'স্বাস্থ্য বাতায়ন', '16263', 'national', '', '24/7'],
        ['Barguna control room', 'বরগুনা নিয়ন্ত্রণ কক্ষ', '0448000000', 'district', '1004', ''],
    ]);

    $result = $this->rules->import($draft, $file);

    expect($result)->toBe(['replaced' => 2, 'written' => 3, 'sha256' => hash('sha256', $file)])
        ->and(DB::table('helplines')->where('rule_set_id', $draft->id)->orderBy('sort')->pluck('name_en')->all())->toBe(['National emergency', 'Health helpline', 'Barguna control room'])
        ->and(DB::table('helplines')->where('rule_set_id', $draft->id)->orderBy('sort')->pluck('sort')->all())->toBe([1, 2, 3])
        ->and(DB::table('helplines')->where('rule_set_id', $draft->id)->where('scope', 'district')->value('area_id'))->toBe(DB::table('areas')->where('code', '1004')->value('id'));

    $audit = DB::table('audit_logs')->where('subject_id', $draft->id)->where('action', 'like', 'rule_set.entr%')->get();
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->action)->toBe('rule_set.entries_imported')
        // jsonb keeps its own key order (shorter keys first), so the keys are compared as a set.
        ->and(json_decode((string) $audit[0]->after, true))->toEqual([
            'entries_replaced' => 2, 'entries_written' => 3, 'file_sha256' => hash('sha256', $file), 'kind' => 'helplines',
        ]);
});

it('strips a byte order mark, reads Windows line ends and takes the columns in any order', function (): void {
    $draft = ($this->draft)(RuleSetKind::Helplines);
    $file = "\u{FEFF}".str_replace("\n", "\r\n", ($this->csv)(
        ['number', 'scope', 'area_code', 'available', 'name_bn', 'name_en'],
        [['999', 'national', '', '24/7', 'জাতীয় জরুরি সেবা', 'National emergency']],
    ));

    expect($this->rules->import($draft, $file)['written'])->toBe(1)
        ->and(DB::table('helplines')->where('rule_set_id', $draft->id)->value('name_en'))->toBe('National emergency');
});

it('lists every bad line with its number and messages, and writes nothing', function (): void {
    $draft = ($this->draft)(RuleSetKind::MedicineRules);
    $kept = RuleSetFixtures::entry(RuleSetKind::MedicineRules, $draft->id, ['generic_name' => 'paracetamol']);
    $header = ['generic_name', 'medicine_id', 'list_tag', 'applies_when', 'on_violation', 'reason_en', 'reason_bn', 'note'];
    $file = ($this->csv)($header, [
        ['paracetamol', '', 'O', '{}', 'allow', '', '', ''],
        ['paracetamoll', '', 'A', '{"video_seconds_below":"setting"}', 'refuse', 'List A medicine: needs a video consult.', '', ''],
        ['amoxicillin', '', 'C', '{}', 'warn', 'x', '', ''],
        ['AMOXICILLIN', '', 'B1', '{"label_not":"follow_up"}', 'warn', 'Usually in a follow-up.', '', ''],
    ]);

    $failed = ($this->failure)($draft, $file);

    expect(array_column($failed->lines, 'line'))->toBe([3, 4])
        ->and(implode(' ', $failed->lines[0]['messages']))->toContain('generic_name')
        ->and(implode(' ', $failed->lines[1]['messages']))->toContain('list_tag')
        ->and($failed->total)->toBe(2)
        ->and(DB::table('medicine_rules')->where('rule_set_id', $draft->id)->pluck('id')->all())->toBe([$kept])
        ->and(DB::table('audit_logs')->where('subject_id', $draft->id)->count())->toBe(0);
});

it('stores a generic name trimmed and in lower case, so it keeps matching the medicine list', function (): void {
    $draft = ($this->draft)(RuleSetKind::MedicineRules);
    $header = ['generic_name', 'medicine_id', 'list_tag', 'applies_when', 'on_violation', 'reason_en', 'reason_bn', 'note'];

    $this->rules->import($draft, ($this->csv)($header, [['  Amoxicillin ', '', 'A', '{"video_seconds_below":"setting"}', 'refuse', 'Needs a video consult.', '', '']]));

    expect(DB::table('medicine_rules')->where('rule_set_id', $draft->id)->value('generic_name'))->toBe('amoxicillin');
});

it('refuses a line that is not valid UTF-8 as a line problem, before anything is written', function (): void {
    $draft = ($this->draft)(RuleSetKind::Helplines);
    $file = ($this->csv)(RULE_SET_IMPORT_HELPLINES, [
        ['National emergency', 'জাতীয় জরুরি সেবা', '999', 'national', '', '24/7'],
        ["Bad \xC3\x28 text", 'নমুনা', '16263', 'national', '', ''],
    ]);

    $failed = ($this->failure)($draft, $file);

    expect(array_column($failed->lines, 'line'))->toBe([3])
        ->and(implode(' ', $failed->lines[0]['messages']))->toContain('UTF-8')
        ->and(DB::table('helplines')->where('rule_set_id', $draft->id)->count())->toBe(0);
});

it('refuses two lines that are the same entry', function (): void {
    $draft = ($this->draft)(RuleSetKind::Helplines);
    $file = ($this->csv)(RULE_SET_IMPORT_HELPLINES, [
        ['National emergency', 'জাতীয় জরুরি সেবা', '999', 'national', '', '24/7'],
        ['Emergency again', 'আবার', '999', 'national', '', ''],
    ]);

    $failed = ($this->failure)($draft, $file);

    expect(array_column($failed->lines, 'line'))->toBe([3])
        ->and(implode(' ', $failed->lines[0]['messages']))->toContain('line 2');
});

it('refuses a file whose header does not name the columns of the kind, and an empty file', function (array $header): void {
    $draft = ($this->draft)(RuleSetKind::Helplines);

    $failed = ($this->failure)($draft, ($this->csv)($header, [['National emergency', 'জাতীয় জরুরি সেবা', '999', 'national', '', '24/7']]));

    expect($failed->lines)->toBe([])
        ->and($failed->getMessage())->toContain('header');
    expect(fn () => $this->rules->import($draft, ''))->toThrow(RuleSetImportFailed::class);
})->with([
    'a column missing' => [['name_en', 'name_bn', 'number', 'scope', 'area_code']],
    'a column the kind does not have' => [[...RULE_SET_IMPORT_HELPLINES, 'colour']],
    'a column twice' => [['name_en', 'name_en', 'number', 'scope', 'area_code', 'available']],
]);

it('refuses more than 5,000 lines and more than 1 MB, and writes nothing', function (): void {
    $draft = ($this->draft)(RuleSetKind::Helplines);
    $line = ['National emergency', 'জাতীয় জরুরি সেবা', '999', 'national', '', '24/7'];

    $tooMany = ($this->failure)($draft, ($this->csv)(RULE_SET_IMPORT_HELPLINES, array_fill(0, 5001, $line)));
    $tooBig = ($this->failure)($draft, ($this->csv)(RULE_SET_IMPORT_HELPLINES, [$line])."\n".str_repeat('x', 1024 * 1024));

    expect($tooMany->getMessage())->toContain('5000')
        ->and($tooBig->getMessage())->toContain('1 MB')
        ->and(DB::table('helplines')->where('rule_set_id', $draft->id)->count())->toBe(0);
});

it('lists the first 100 bad lines and counts them all', function (): void {
    $draft = ($this->draft)(RuleSetKind::Helplines);
    $lines = array_map(fn (int $n): array => ["Line {$n}", 'নমুনা', 'not a number', 'national', '', ''], range(1, 150));

    $failed = ($this->failure)($draft, ($this->csv)(RULE_SET_IMPORT_HELPLINES, $lines));

    expect($failed->lines)->toHaveCount(100)
        ->and($failed->lines[0]['line'])->toBe(2)
        ->and($failed->lines[99]['line'])->toBe(101)
        ->and($failed->total)->toBe(150)
        ->and($failed->getMessage())->toContain('150');
});

it('stores a cell that starts with = + - or @ as typed, never evaluated', function (): void {
    $draft = ($this->draft)(RuleSetKind::Helplines);
    $file = ($this->csv)(RULE_SET_IMPORT_HELPLINES, [
        ['National emergency', 'জাতীয় জরুরি সেবা', '999', 'national', '', '24/7'],
        ['=HYPERLINK("http://example.test","x")', '+নমুনা', '16263', 'national', '', '@all hours'],
    ]);

    $this->rules->import($draft, $file);

    expect(DB::table('helplines')->where('rule_set_id', $draft->id)->where('number', '16263')->first(['name_en', 'name_bn', 'available']))
        ->toEqual((object) ['name_en' => '=HYPERLINK("http://example.test","x")', 'name_bn' => '+নমুনা', 'available' => '@all hours']);
});

describe('the route', function (): void {
    it('carries the upload limiter and the manage key', function (): void {
        $route = Route::getRoutes()->match(request()->create('/admin/rule-data/helplines/'.RuleSetFixtures::draft(RuleSetKind::Helplines).'/import', 'POST'));

        expect($route->gatherMiddleware())->toContain('throttle:upload', 'can:admin.clinical_rules.manage')
            ->and($route->gatherMiddleware())->not->toContain('throttle:api');
    });

    it('asks to confirm the replace when the draft holds entries, then replaces them', function (): void {
        $draft = ($this->draft)(RuleSetKind::Helplines);
        RuleSetFixtures::entry(RuleSetKind::Helplines, $draft->id, ['name_en' => 'Old row']);
        RuleDataFixtures::adminLogin(['ML']);
        $url = RuleDataFixtures::setUrl(RuleSetKind::Helplines, $draft->id, 'import');
        $headers = RuleDataFixtures::inertia(url(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $draft->id)));
        $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('helplines.csv', ($this->csv)(RULE_SET_IMPORT_HELPLINES, [
            ['National emergency', 'জাতীয় জরুরি সেবা', '999', 'national', '', '24/7'],
        ]));

        $this->withHeaders($headers)->post($url, ['file' => $file()])->assertRedirect()->assertSessionHasErrors('confirmReplace');
        expect(DB::table('helplines')->where('rule_set_id', $draft->id)->pluck('name_en')->all())->toBe(['Old row']);

        $this->withHeaders($headers)->post($url, ['file' => $file(), 'confirmReplace' => true])->assertRedirect()->assertSessionHasNoErrors();
        expect(DB::table('helplines')->where('rule_set_id', $draft->id)->pluck('name_en')->all())->toBe(['National emergency']);
    });

    it('sends the line problems back to the page, each under its line', function (): void {
        $draft = ($this->draft)(RuleSetKind::Helplines);
        RuleDataFixtures::adminLogin(['ML']);
        $file = UploadedFile::fake()->createWithContent('helplines.csv', ($this->csv)(RULE_SET_IMPORT_HELPLINES, [
            ['National emergency', 'জাতীয় জরুরি সেবা', '999', 'national', '', '24/7'],
            ['Bad number', 'নমুনা', 'call us', 'national', '', ''],
        ]));

        $this->withHeaders(RuleDataFixtures::inertia(url(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $draft->id))))
            ->post(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $draft->id, 'import'), ['file' => $file, 'confirmReplace' => true])
            ->assertRedirect()
            ->assertSessionHasErrors(['file', 'line.3']);
        expect(DB::table('helplines')->where('rule_set_id', $draft->id)->count())->toBe(0);
    });

    it('refuses a file that is not a CSV text file or is larger than 1 MB at the form', function (): void {
        $draft = ($this->draft)(RuleSetKind::Helplines);
        RuleDataFixtures::adminLogin(['ML']);
        $url = RuleDataFixtures::setUrl(RuleSetKind::Helplines, $draft->id, 'import');
        $headers = RuleDataFixtures::inertia(url(RuleDataFixtures::setUrl(RuleSetKind::Helplines, $draft->id)));

        $this->withHeaders($headers)->post($url, ['file' => UploadedFile::fake()->create('list.csv', 1100), 'confirmReplace' => true])->assertSessionHasErrors('file');
        $this->withHeaders($headers)->post($url, ['confirmReplace' => true])->assertSessionHasErrors('file');
    });
});
