<?php

declare(strict_types=1);

use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContentFixtures;
use Tests\Support\SettingsFixtures;

/*
 * The BBS geocode import of AD-34 (plan-WP-09 decision 23, limits as decision 20): a UTF-8 CSV with the header
 * `code,parent_code,level,name_en,name_bn` (BOM stripped), at most 1 MB and 5,000 rows. It only adds: a missing area
 * below an existing parent (or below a parent the same file adds on an earlier line); a code that exists already is
 * reported when its names differ and is never changed. A preview first (apply 0) writes nothing; apply writes all
 * the new areas or none, out of coverage (coverage is a deliberate switch, decision 22), with one summary audit row.
 * The route counts against the limiter `upload`.
 */

const AREAS_IMPORT_HEADER = "code,parent_code,level,name_en,name_bn\n";

beforeEach(function (): void {
    $this->clock = SettingsFixtures::bootRoutes();
    $this->tree = ContentFixtures::tree();
    SettingsFixtures::adminLogin(['OPS']);
});

function areasImportFile(string $csv, string $name = 'bbs.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $csv);
}

function areasImport(mixed $test, string $csv, bool $apply): TestResponse
{
    return $test->post('/admin/areas/import', ['file' => areasImportFile($csv), 'apply' => $apply ? '1' : '0']);
}

/** @return list<string> the T- codes in the table */
function areasImportCodes(): array
{
    return DB::table('areas')->where('code', 'like', 'T-%')->orderBy('code')->pluck('code')->all();
}

function areasImportGood(): string
{
    return AREAS_IMPORT_HEADER
        ."T-100419,T-1004,upazila,Bamna,বামনা\n"
        ."T-1009,T-10,district,Jhalokati,ঝালকাঠি\n"
        ."T-100940,T-1009,upazila,Jhalokati Sadar,ঝালকাঠি সদর\n"
        ."T-100409,T-1004,upazila,Amtali Upazila,আমতলী\n"
        ."T-100428,T-1004,upazila,Barguna Sadar,বরগুনা সদর\n";
}

it('previews an import without writing anything, and says what it would add and which names differ', function (): void {
    $before = areasImportCodes();

    areasImport($this, areasImportGood(), apply: false)
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('inertia.flash_data.toast', fn (array $toast): bool => $toast['type'] === 'info'
            && $toast['message'] === Words::get('admin_areas.import.preview_done', ['added' => 3, 'differences' => 1]));

    expect(areasImportCodes())->toBe($before)
        ->and(DB::table('audit_logs')->where('action', 'areas.imported')->count())->toBe(0);
});

it('adds the missing areas below existing parents and parents of the same file, out of coverage, with one audit row', function (): void {
    areasImport($this, areasImportGood(), apply: true)
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('inertia.flash_data.toast', fn (array $toast): bool => $toast['type'] === 'success'
            && $toast['message'] === Words::get('admin_areas.import.applied', ['added' => 3, 'differences' => 1]));

    $bamna = DB::table('areas')->where('code', 'T-100419')->first();
    $jhalokati = DB::table('areas')->where('code', 'T-1009')->first();
    $sadar = DB::table('areas')->where('code', 'T-100940')->first();
    $audit = DB::table('audit_logs')->where('action', 'areas.imported')->get();

    expect([$bamna->level, $bamna->parent_id, $bamna->name_en, $bamna->name_bn, $bamna->in_coverage])
        ->toBe(['upazila', $this->tree['districts'][0]->id, 'Bamna', 'বামনা', false])
        ->and([$jhalokati->level, $jhalokati->parent_id, $jhalokati->in_coverage])->toBe(['district', $this->tree['division']->id, false])
        ->and($sadar->parent_id)->toBe($jhalokati->id)
        // A code that exists keeps its names: the difference is reported, never written.
        ->and(DB::table('areas')->where('code', 'T-100409')->value('name_en'))->toBe('Amtali')
        // A district with no covered upazila below stays out of coverage; the division keeps its stored flag.
        ->and(ContentFixtures::covered($this->tree['division']))->toBeTrue()
        ->and($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]->after, true))->toMatchArray(['added' => 3, 'codes' => ['T-100419', 'T-1009', 'T-100940']]);
});

it('reads a file that starts with a UTF-8 BOM and ends lines with CRLF', function (): void {
    $csv = "\u{FEFF}".str_replace("\n", "\r\n", AREAS_IMPORT_HEADER."T-100419,T-1004,upazila,Bamna,বামনা\n");

    areasImport($this, $csv, apply: true)->assertRedirect()->assertSessionHasNoErrors();

    expect(DB::table('areas')->where('code', 'T-100419')->value('name_bn'))->toBe('বামনা');
});

it('refuses the whole file when a line is wrong, naming the line, and adds nothing', function (string $line): void {
    $before = areasImportCodes();
    $csv = AREAS_IMPORT_HEADER."T-100419,T-1004,upazila,Bamna,বামনা\n".$line."\n";

    $response = areasImport($this, $csv, apply: true);

    $response->assertRedirect()->assertSessionHasErrors(['file']);
    $message = (string) session('errors')->first('file');
    expect($message)->toContain('3')
        ->and(areasImportCodes())->toBe($before);
})->with([
    'an unknown parent' => ['T-999901,T-9999,upazila,Nowhere,কোথাও না'],
    'a parent of the wrong level' => ['T-100499,T-10,upazila,Skip,লাফ'],
    'a level that is not division, district or upazila' => ['T-10040901,T-100409,union,Union,ইউনিয়ন'],
    'an empty English name' => ['T-100498,T-1004,upazila,,নাম'],
    'an empty Bangla name' => ['T-100497,T-1004,upazila,Name,'],
    'a code twice in the file' => ['T-100419,T-1004,upazila,Bamna again,বামনা'],
    'a control character' => ["T-100496,T-1004,upazila,Bad\u{0007},নাম"],
    'too few columns' => ['T-100495,T-1004,upazila,Name'],
    'a code with spaces' => ['T 100494,T-1004,upazila,Name,নাম'],
]);

it('refuses a file with another header, not in UTF-8, above 1 MB or above 5,000 rows', function (Closure $csv): void {
    $before = areasImportCodes();

    areasImport($this, $csv(), apply: true)->assertRedirect()->assertSessionHasErrors(['file']);

    expect(areasImportCodes())->toBe($before);
})->with([
    'another header' => [fn (): string => "code,parent,level,name_en,name_bn\nT-100419,T-1004,upazila,Bamna,বামনা\n"],
    'not UTF-8' => [fn (): string => AREAS_IMPORT_HEADER."T-100419,T-1004,upazila,Bamna,\xE0\xA6\n"],
    'above 1 MB' => [fn (): string => AREAS_IMPORT_HEADER.str_repeat("T-100419,T-1004,upazila,Bamna,বামনা\n", 25_000)],
    'above 5,000 rows' => [fn (): string => AREAS_IMPORT_HEADER.implode('', array_map(fn (int $i): string => "T-X{$i},T-1004,upazila,U{$i},উ\n", range(1, 5001)))],
    'empty' => [fn (): string => ''],
]);

it('counts the import against the upload limiter: the request after the last allowed one is a 429 and adds nothing', function (): void {
    app(SettingsService::class)->asSystem()->set('rate_limits.upload', [2, 60], SettingScope::global(), 'Small window for the test');
    $csv = AREAS_IMPORT_HEADER."T-100419,T-1004,upazila,Bamna,বামনা\n";

    areasImport($this, $csv, apply: false)->assertRedirect();
    areasImport($this, $csv, apply: false)->assertRedirect();
    $refused = areasImport($this, $csv, apply: true);

    $refused->assertStatus(429);
    expect($refused->headers->get('Retry-After'))->not->toBeNull()
        ->and(DB::table('areas')->where('code', 'T-100419')->exists())->toBeFalse();
});

it('lets only OPS and ADM import', function (): void {
    SettingsFixtures::adminLogin(['CE']);

    areasImport($this, AREAS_IMPORT_HEADER."T-100419,T-1004,upazila,Bamna,বামনা\n", apply: true)->assertForbidden();

    expect(DB::table('areas')->where('code', 'T-100419')->exists())->toBeFalse();
});
