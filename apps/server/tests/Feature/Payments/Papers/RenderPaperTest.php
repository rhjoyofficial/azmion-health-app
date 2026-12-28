<?php

declare(strict_types=1);

use App\Core\Documents\PdfMaker;
use App\Core\Documents\PdfNotMade;
use App\Core\Documents\PrintPage;
use App\Core\Files\Bucket;
use App\Core\Files\Encryption;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Notify\Models\Notification;
use App\Core\Time\TestClock;
use App\Modules\Payments\Actions\Papers\IssuePaper;
use App\Modules\Payments\Actions\Papers\MissingPapers;
use App\Modules\Payments\Actions\Papers\RenderPaper;
use App\Modules\Payments\Jobs\CountLatePapersJob;
use App\Modules\Payments\Jobs\RenderPaperJob;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Invoice;
use App\Modules\Payments\Support\MoneyNotices;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\IndexPlan;
use Tests\Support\PaperFixtures as Papers;
use Tests\Support\PayFixtures as Pay;

/*
 * The file of a paper (plan-WP-13 decision 36): made once, stored encrypted, the same for ever. When the PDF maker is away the paper waits and
 * is tried again; the payment never notices. Runs against the real storage, in the bucket of the tests.
 */

beforeEach(function (): void {
    $this->clock = Pay::boot();
    Queue::fake();
    $this->maker = Papers::maker();
    $this->paper = static fn (?Checkout $basket = null): Invoice => app(IssuePaper::class)->ofBasket(($basket ?? Papers::bought())->id)[0];
    $this->render = static fn (string $paperId): bool => app(RenderPaper::class)->handle($paperId);
    $this->sweep = static fn () => app()->call([new RenderPaperJob, 'handle']);
    $this->files = static fn (): int => StoredFile::query()->whereNull('deleted_at')->count();
});

afterEach(fn () => Papers::cleanBucket());

it('stores the file in the bucket of clinical papers, in an envelope, named by its number', function (): void {
    $paper = ($this->paper)();

    expect(($this->render)($paper->id))->toBeTrue();

    $file = StoredFile::query()->findOrFail($paper->refresh()->pdf_file_id);
    $stored = Papers::stored($file);
    expect([$file->bucket, $file->encryption, $file->mime, $file->owner_person_id])->toBe([Bucket::ClinicalDocs, Encryption::Envelope, 'application/pdf', $paper->person_id])
        ->and($file->object_key)->toBe("invoices/2027/01/{$file->id}.pdf")
        ->and(app(FileStore::class)->originalName($file))->toBe('RCT-2027-000001.pdf')
        ->and($stored)->not->toStartWith('%PDF')->not->toContain('paper 1', 'RCT', '/Type')
        ->and($bytes = app(FileStore::class)->read($file))->toBe(Papers::pdf('paper 1'))->and($file->sha256)->toBe(hash('sha256', $bytes));
});

it('makes it once: asked again, it is the same file', function (): void {
    $paper = ($this->paper)();
    ($this->render)($paper->id);
    $fileId = $paper->refresh()->pdf_file_id;

    expect(($this->render)($paper->id))->toBeFalse()->and($paper->refresh()->pdf_file_id)->toBe($fileId)->and($this->maker->pages)->toHaveCount(1)->and(($this->files)())->toBe(1);
});

it('keeps the first file when two workers make one, and throws the other away', function (): void {
    $paper = ($this->paper)();
    $first = $this->maker;
    app()->instance(PdfMaker::class, new class($first, $paper->id) implements PdfMaker
    {
        public function __construct(private readonly PdfMaker $first, private readonly string $paperId) {}

        public function make(PrintPage $page): string
        {
            // While this one still works, the other one is done.
            app()->instance(PdfMaker::class, $this->first);
            app()->forgetInstance(RenderPaper::class);
            app(RenderPaper::class)->handle($this->paperId);

            return Papers::pdf('the slow one');
        }
    });

    expect(($this->render)($paper->id))->toBeFalse();

    $kept = StoredFile::query()->whereNull('deleted_at')->sole();
    expect($paper->refresh()->pdf_file_id)->toBe($kept->id)->and(app(FileStore::class)->read($kept))->toBe(Papers::pdf('paper 1'))
        ->and(Papers::bucket()->exists(StoredFile::query()->whereNotNull('deleted_at')->sole()->object_key))->toBeFalse()
        ->and(Notification::query()->where('template_key', MoneyNotices::RECEIPT_READY)->count())->toBe(1);
});

it('waits while the maker is away, and nothing of the payment changes', function (): void {
    $basket = Papers::bought();
    $paper = ($this->paper)($basket);
    $before = [$basket->refresh()->toArray(), DB::table('payments')->get()->toArray()];
    $this->maker->refusal = PdfNotMade::away('no answer');

    expect(fn () => ($this->render)($paper->id))->toThrow(PdfNotMade::class)
        ->and($paper->refresh()->pdf_file_id)->toBeNull()->and(StoredFile::query()->count())->toBe(0)
        ->and([$basket->refresh()->toArray(), DB::table('payments')->get()->toArray()])->toEqual($before);

    $this->maker->refusal = null;
    expect(($this->render)($paper->id))->toBeTrue()->and($paper->refresh()->pdf_file_id)->not->toBeNull();
});

it('tells the payer once that the receipt is ready, and says nothing about a credit note', function (): void {
    $basket = Papers::bought();
    $paper = ($this->paper)($basket);
    $note = app(IssuePaper::class)->ofRefund(Papers::back($basket->id)->id);

    ($this->render)($paper->id);
    ($this->render)($paper->id);
    ($this->render)((string) $note?->id);

    $told = Notification::query()->where('template_key', 'like', 'money.%')->sole();
    expect([$told->template_key, $told->user_id, $told->data])->toBe([MoneyNotices::RECEIPT_READY, $basket->payer_user_id, ['id' => $basket->id, 'type' => 'checkout']]);
});

it('sweeps up every paper without a file, the oldest first', function (): void {
    $papers = [($this->paper)(), ($this->paper)(), ($this->paper)()];
    ($this->render)($papers[1]->id);

    ($this->sweep)();

    expect(Invoice::query()->whereNull('pdf_file_id')->count())->toBe(0)->and($this->maker->pages)->toHaveCount(3)
        ->and($this->maker->pages[1]->html)->toContain($papers[0]->number)->and($this->maker->pages[2]->html)->toContain($papers[2]->number);
});

it('stops asking when the maker is away, instead of knocking for every paper', function (): void {
    Exceptions::fake();
    foreach (range(1, 4) as $ignored) {
        ($this->paper)();
    }
    $this->maker->refusal = PdfNotMade::away('no answer');

    ($this->sweep)();

    // Two, not one: a page that brings the maker down must not stand in front of all others for ever.
    expect($this->maker->pages)->toHaveCount(2);
    Exceptions::assertReported(PdfNotMade::class);
});

it('goes on behind a paper that can not be made', function (): void {
    Exceptions::fake();
    [$wrong, $right] = [($this->paper)(), ($this->paper)()];
    app()->instance(PdfMaker::class, new class($wrong->number) implements PdfMaker
    {
        public function __construct(private readonly string $wrong) {}

        public function make(PrintPage $page): string
        {
            return str_contains($page->html, $this->wrong) ? throw PdfNotMade::wrong('2 pages instead of 1') : Papers::pdf('right');
        }
    });

    ($this->sweep)();

    expect($wrong->refresh()->pdf_file_id)->toBeNull()->and($right->refresh()->pdf_file_id)->not->toBeNull();
    Exceptions::assertReported(PdfNotMade::class);
});

it('reaches a good paper behind forty broken ones within two rounds', function (): void {
    Exceptions::fake();
    $broken = array_map(fn (): string => ($this->paper)()->number, range(1, 40));
    $good = ($this->paper)();
    // A page takes a second, and forty do not fit into one round.
    app()->instance(PdfMaker::class, $maker = new class($broken, $this->clock) implements PdfMaker
    {
        public int $asked = 0;

        /** @param  list<string>  $broken */
        public function __construct(private readonly array $broken, private readonly TestClock $clock) {}

        public function make(PrintPage $page): string
        {
            $this->asked++;
            $this->clock->advance('1 second');

            return Str::contains($page->html, $this->broken) ? throw PdfNotMade::wrong('2 pages instead of 1') : Papers::pdf('right');
        }
    });

    ($this->sweep)();
    expect($maker->asked)->toBeLessThan(40)->and($good->refresh()->pdf_file_id)->toBeNull();
    $this->clock->advance('5 minutes');
    ($this->sweep)();
    expect($good->refresh()->pdf_file_id)->not->toBeNull();
});

it('asks for a paper that nobody has tried before one that failed', function (): void {
    Exceptions::fake();
    $failed = ($this->paper)();
    $this->maker->refusal = PdfNotMade::wrong('2 pages instead of 1');
    $this->clock->advance('1 minute');
    ($this->sweep)();
    $this->clock->advance('1 minute');
    $new = ($this->paper)();

    expect(app(MissingPapers::class)->files())->toBe([$new->id, $failed->id]);
});

it('writes the failure of a paper down once, not every five minutes', function (): void {
    Exceptions::fake();
    ($this->paper)();
    $this->maker->refusal = PdfNotMade::wrong('2 pages instead of 1');

    foreach (range(1, 3) as $ignored) {
        $this->clock->advance('5 minutes');
        ($this->sweep)();
    }

    expect($this->maker->pages)->toHaveCount(3);
    Exceptions::assertReportedCount(1);
});

it('says in one line that the maker is away, whichever papers it was asked for, and in another what is wrong with one paper', function (): void {
    Exceptions::fake();
    foreach (range(1, 10) as $ignored) {
        ($this->paper)();
    }
    $this->maker->refusal = PdfNotMade::away('no answer');
    foreach (range(1, 3) as $ignored) {
        $this->clock->advance('5 minutes');
        ($this->sweep)();
    }
    $asked = array_unique(array_map(static fn (PrintPage $page): string => $page->html, $this->maker->pages));
    expect(count($asked))->toBeGreaterThan(2);
    Exceptions::assertReportedCount(1);

    $this->maker->refusal = null;
    $this->clock->advance('5 minutes');
    ($this->sweep)();
    ($this->paper)();
    $this->maker->refusal = PdfNotMade::wrong('2 pages instead of 1');
    ($this->sweep)();
    Exceptions::assertReportedCount(2);
});

it('says once a day, in one line, how many papers have waited for more than a day', function (): void {
    Exceptions::fake();
    $lines = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $line) use (&$lines): void {
        $lines[] = [$line->level, $line->message, $line->context];
    });
    $papers = [($this->paper)(), ($this->paper)(), ($this->paper)()];
    ($this->render)($papers[0]->id);
    app()->call([new CountLatePapersJob, 'handle']);
    expect($lines)->toBe([]);

    $this->clock->advance('25 hours');
    ($this->paper)();
    app()->call([new CountLatePapersJob, 'handle']);
    expect($lines)->toBe([['error', 'payments: papers have waited for their file for more than a day', ['count' => 2]]]);

    // The count speaks for them: the round of every five minutes tries them and says nothing more.
    $this->maker->refusal = PdfNotMade::wrong('2 pages instead of 1');
    ($this->sweep)();
    expect($this->maker->pages)->toHaveCount(4);
    Exceptions::assertReportedCount(1);
});

it('a failed job of one paper is written down and does not end the worker', function (): void {
    Exceptions::fake();
    $this->maker->refusal = PdfNotMade::away('no answer');

    app()->call([new RenderPaperJob(($this->paper)()->id), 'handle']);

    Exceptions::assertReported(PdfNotMade::class);
});

it('finds the papers without a file by their index', function (): void {
    $plans = [];
    DB::listen(function ($query) use (&$plans): void {
        $plans[] = [$query->sql, $query->bindings];
    });
    app(MissingPapers::class)->files();

    expect(IndexPlan::of(...$plans[0]))->toContain('invoices_without_pdf_index');
});
