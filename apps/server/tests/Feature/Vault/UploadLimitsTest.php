<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\ImageLimits;
use App\Core\Files\ImageReencoder;
use App\Core\Files\Models\StoredFile;
use App\Core\Time\TestClock;
use App\Modules\Vault\Actions\Uploads\StoreUploadPage;
use App\Modules\Vault\Models\UploadSession;
use App\Modules\Vault\Support\OneUploadAtATime;
use App\Modules\Vault\Support\RedrawFunnel;
use App\Modules\Vault\Support\UploadLimits;
use App\Modules\Vault\Support\UploadRefused;
use Database\Seeders\Core\SettingDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Support\ContentFixtures;
use Tests\Support\UploadPictures;

/*
 * How large a stored page is, and what one upload may cost the server (plan-WP-18 decisions 10, 13 and 55): the ladder down
 * to the target, the floor under it, the picture that is refused before it is decoded, the funnel and the lock per login.
 */

beforeEach(function (): void {
    TestClock::install();
    $this->seed(SettingDefinitionSeeder::class);
    $this->session = UploadSession::factory()->create(['target_bytes' => 1024 * 1024]);
    $this->actingAs($this->session->user);
});

afterEach(fn () => ContentFixtures::removeObjects());

/** What the server's own redraw of these bytes weighs with this long edge. */
function uploadRedrawn(string $bytes, int $edge): int
{
    return strlen((new ImageReencoder)->reencode($bytes, new ImageLimits(minSide: 200, maxSide: $edge, downscale: true))->bytes);
}

/** The long edge of the stored page and its weight, with this target. @return array{0: int, 1: int} */
function uploadStored(UploadSession $session, string $bytes, int $target): array
{
    $session->update(['target_bytes' => $target]);
    $page = app(StoreUploadPage::class)->handle($session, 1, UploadPictures::upload($bytes));
    $size = getimagesizefromstring(app(FileStore::class)->read(StoredFile::query()->findOrFail($page->file->id)));

    expect($size === false ? null : [$size[0], $size[1]])->toBe([$page->widthPx, $page->heightPx]);

    return [max($page->widthPx, $page->heightPx), $page->file->size_bytes];
}

function uploadReason(Closure $work): ?string
{
    try {
        $work();
    } catch (UploadRefused $refused) {
        return $refused->reason;
    }

    return null;
}

it('stores a page as large as it came when it fits', function (): void {
    [$edge, $bytes] = uploadStored($this->session, UploadPictures::report(), 1024 * 1024);

    expect($edge)->toBe(2000)
        ->and($bytes)->toBeLessThanOrEqual(1024 * 1024);
});

it('goes down by steps of 0.8 of the page, and no further than needed', function (int $edge): void {
    // Sent at a low quality: small enough to be let in, larger once the server writes it at its own quality.
    $sent = UploadPictures::report(quality: 10);
    $target = uploadRedrawn($sent, $edge);
    expect(strlen($sent))->toBeLessThanOrEqual($target);

    expect(uploadStored($this->session, $sent, $target))->toBe([$edge, $target]);
})->with([2000, 1600, 1280, 1024, 900]);

it('takes a page of 1000 px to the floor of 900 and not to 800', function (): void {
    $sent = UploadPictures::noise(1000, 700, 20);
    $target = uploadRedrawn($sent, 1000) - 1;
    expect(strlen($sent))->toBeLessThanOrEqual($target)
        ->and(uploadRedrawn($sent, 900))->toBeLessThanOrEqual($target);

    expect(uploadStored($this->session, $sent, $target)[0])->toBe(UploadLimits::MIN_EDGE_PX);
});

it('never makes a small page smaller or larger: it fits as it is, or it is refused', function (int $edge): void {
    $sent = UploadPictures::noise($edge, 600, 20);
    $redrawn = uploadRedrawn($sent, $edge);
    expect(strlen($sent))->toBeLessThan($redrawn);

    expect(uploadStored($this->session, $sent, $redrawn))->toBe([$edge, $redrawn]);
    $this->session->update(['target_bytes' => $redrawn - 1]);
    expect(uploadReason(fn () => app(StoreUploadPage::class)->handle($this->session, 2, UploadPictures::upload($sent))))->toBe('cannot_reach_target')
        ->and(StoredFile::query()->count())->toBe(1);
})->with(['at the floor' => 900, 'under the floor' => 700]);

it('takes a page at 99 percent of the target, and not one byte above it', function (): void {
    $sent = UploadPictures::report();
    $target = intdiv(strlen($sent) * 100, 99);

    [, $stored] = uploadStored($this->session, $sent, $target);
    $this->session->update(['target_bytes' => strlen($sent) - 1]);

    expect($stored)->toBeLessThanOrEqual($target)
        ->and(uploadReason(fn () => app(StoreUploadPage::class)->handle($this->session, 2, UploadPictures::upload($sent))))->toBe('page_too_large');
});

it('keeps small print readable at the smallest target the office may set', function (): void {
    // Print of 8 points has small letters of about 4 points (1/18 inch): 6 px for them make 1263 px for the long side of A4.
    // This page weighs 453 KB at 1280 px and 320 KB at 1024 px after the server's redraw.
    [$edge, $bytes] = uploadStored($this->session, UploadPictures::report(quality: 10), UploadLimits::MIN_TARGET_KB * 1024);

    expect($edge)->toBeGreaterThanOrEqual(1263)
        ->and($bytes)->toBeLessThanOrEqual(UploadLimits::MIN_TARGET_KB * 1024);
});

it('refuses 25 megapixels from the header, before a pixel is decoded', function (): void {
    $bomb = UploadPictures::upload(UploadPictures::plainJpeg(6144, 4096));
    expect($bomb->getSize())->toBeLessThan(1048576);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();

    $reason = uploadReason(fn () => app(StoreUploadPage::class)->handle($this->session, 1, $bomb));

    // Decoded it would be about 100 MB.
    expect($reason)->toBe('page_too_wide')
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(16 * 1048576);
});

it('does not even read a file above the target', function (): void {
    $file = UploadPictures::upload(UploadPictures::heavyJpeg(15 * 1048576));
    memory_reset_peak_usage();
    $before = memory_get_usage();

    $reason = uploadReason(fn () => app(StoreUploadPage::class)->handle($this->session, 1, $file));

    expect($reason)->toBe('page_too_large')
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(4 * 1048576);
});

it('redraws two pictures at a time; a third waits five seconds and is told to come back', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $funnel = app(RedrawFunnel::class);
    $page = fn () => app(StoreUploadPage::class)->handle($this->session, 1, UploadPictures::upload(UploadPictures::plainJpeg(400, 300)));

    expect(config('core.files.reencode_parallel'))->toBe(2);
    $refused = $funnel->run(fn () => $funnel->run(function () use ($page): ?UploadRefused {
        try {
            $page();
        } catch (UploadRefused $problem) {
            return $problem;
        }

        return null;
    }));

    expect([$refused?->reason, $refused?->status, $refused?->retryAfter])->toBe(['busy_try_again', 503, 5])
        ->and(StoredFile::query()->count())->toBe(0)
        ->and(UploadSession::query()->findOrFail($this->session->id)->status)->toBe('received')
        ->and(DB::table('audit_logs')->where('action', 'vault.upload.refused')->count())->toBe(0)
        // Both are done now.
        ->and(uploadReason($page))->toBeNull();
});

it('lets one more in when the server is set up for three', function (): void {
    config(['core.files.reencode_parallel' => 3]);
    $funnel = app(RedrawFunnel::class);

    $page = $funnel->run(fn () => $funnel->run(fn () => app(StoreUploadPage::class)
        ->handle($this->session, 1, UploadPictures::upload(UploadPictures::plainJpeg(400, 300)))));

    expect($page->widthPx)->toBe(400);
});

it('gives the place in the funnel back when a picture is refused', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $broken = substr(UploadPictures::plainJpeg(400, 300), 0, 120);
    foreach ([1, 2, 3] as $try) {
        expect(uploadReason(fn () => app(StoreUploadPage::class)->handle($this->session, $try, UploadPictures::upload($broken))))->toBe('image_unreadable');
    }

    Sleep::assertNeverSlept();
});

it('lets one login send one file at a time', function (): void {
    $lock = app(OneUploadAtATime::class);
    $user = $this->session->user_id;
    $second = null;
    $other = null;

    $first = $lock->run($user, function () use ($lock, $user, &$second, &$other): string {
        try {
            $lock->run($user, fn (): string => 'both at once');
        } catch (UploadRefused $refused) {
            $second = $refused;
        }
        $other = $lock->run('0193f2a0-0000-7000-8000-000000000002', fn (): string => 'somebody else');

        return 'first';
    });
    $fails = uploadReason(fn () => $lock->run($user, fn () => throw UploadRefused::because('image_unreadable')));

    expect([$first, $other])->toBe(['first', 'somebody else'])
        ->and([$second?->reason, $second?->status, $second?->retryAfter])->toBe(['one_upload_at_a_time', 429, 1])
        ->and($fails)->toBe('image_unreadable')
        // Free again, also after a refusal.
        ->and($lock->run($user, fn (): string => 'next'))->toBe('next');
});

it('refuses to run inside a transaction of the caller: a rollback would leave a file nobody knows', function (): void {
    $work = fn () => DB::transaction(fn () => app(StoreUploadPage::class)
        ->handle($this->session, 1, UploadPictures::upload(UploadPictures::plainJpeg(400, 300))));

    expect($work)->toThrow(LogicException::class)
        ->and(StoredFile::query()->count())->toBe(0);
});
