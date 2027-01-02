<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Core\Audit\AuditLogger;
use App\Core\Files\Jobs\ScanFileJob;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\Scan\ScanAge;
use App\Core\Files\Scan\ScanState;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Aws\S3\Exception\S3Exception;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Http\Request;
use Illuminate\Http\Response as PlainResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * The one way to keep, read, link and delete a file (spec/01 section 6.1 and 9, spec/03 section 8.5, FR-FND-10).
 *
 *   $file = $files->store(ObjectPath::vault($personId), $request->file('report'), uploadedBy: $user->id);
 *   $url  = $files->link($file, 'vault.files.show');             // after the module's Policy check
 *   return $files->serve($request, $file, fn (StoredFile $f) => $user->can('view', $item));   // in that route
 *
 * Health files and recordings are sealed by us, so S3 holds only ciphertext and a presigned S3 URL would serve
 * ciphertext: every link is therefore a signed app route that decrypts while it streams. Its life is the setting
 * files.url_minutes, measured by the Clock.
 *
 * A file that is kept as it came (store(), storePdf()) goes out by none of these ways before the scanner found it clean (plan-WP-25
 * decision 25): they all throw FileNotChecked. A page asks stateOf() first and says "is being checked" or "was not accepted".
 */
final class FileStore
{
    private const int MB = 1048576;

    // Uploads up to this size stay in memory while checked; larger ones spill to a temp file.
    private const int MEMORY_BYTES = 8 * self::MB;

    private const int CHUNK = 65536;

    /** The most play() sends at once, so that no viewer holds a worker for a whole video (plan-WP-10 decision 24a). */
    private const int PIECE_BYTES = self::MB;

    // Download extensions for the upload safe list; server-made types fall back to Symfony's MIME table.
    private const array EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/heic' => 'heic',
        'application/pdf' => 'pdf',
        'audio/aac' => 'aac',
        'audio/ogg' => 'ogg',
        'audio/mp4' => 'm4a',
    ];

    public function __construct(
        private readonly Clock $clock,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly BucketDisks $disks,
        private readonly StringEncrypter $encrypter,
        private readonly UrlGenerator $url,
        private readonly ScanAge $scanAge,
    ) {}

    /**
     * A person's upload. The real type is read from the bytes and must be in uploads.allowed_types; the size must
     * stay within uploads.max_original_mb; a PDF with active content is refused.
     *
     * @param  UploadedFile|string|resource  $content
     *
     * @throws FileRefused
     */
    public function store(
        ObjectPath $path,
        mixed $content,
        ?string $originalName = null,
        ?string $ownerPersonId = null,
        ?string $uploadedBy = null,
    ): StoredFile {
        return $this->accept($path, $content, $originalName, $ownerPersonId, $uploadedBy, null)[0];
    }

    /**
     * A person's upload that must be a PDF of at most $maxPages pages: the rules of store(), and the pages, counted in the
     * same reading of the file. PdfPageCount refuses whatever store() refuses in a PDF, and any open action too.
     *
     * @param  UploadedFile|string|resource  $content
     *
     * @throws FileRefused
     */
    public function storePdf(ObjectPath $path, mixed $content, int $maxPages, ?string $uploadedBy = null): StoredPdf
    {
        [$file, $pages] = $this->accept($path, $content, null, null, $uploadedBy, $maxPages);

        return new StoredPdf($file, $pages ?? throw new LogicException('a PDF was kept without a count of its pages'));
    }

    /**
     * The one check of an upload. With $maxPages only a PDF is taken, and its pages are counted while it is checked.
     *
     * @return array{StoredFile, int|null}
     *
     * @throws FileRefused
     */
    private function accept(
        ObjectPath $path,
        mixed $content,
        ?string $originalName,
        ?string $ownerPersonId,
        ?string $uploadedBy,
        ?int $maxPages,
    ): array {
        $allowed = $this->settings->list('uploads.allowed_types');
        if ($maxPages !== null) {
            $allowed = array_values(array_intersect($allowed, ['application/pdf']));
        }
        $maxMb = $this->settings->int('uploads.max_original_mb');

        if ($content instanceof UploadedFile) {
            $originalName ??= $content->getClientOriginalName();
            // Cheap early refusal; the byte count below is the real check.
            if ((int) $content->getSize() > $maxMb * self::MB) {
                throw FileRefused::size($maxMb);
            }
        }

        $intake = $this->intake($content, $maxMb);
        try {
            $mime = ContentType::sniff($intake['head']);
            if ($mime === null || ! in_array($mime, $allowed, true)) {
                throw FileRefused::type($mime, $allowed);
            }
            $pages = null;
            if ($maxPages !== null) {
                $pages = PdfPageCount::of($intake['stream']);
                if ($pages > $maxPages) {
                    throw FileRefused::pdfPages($maxPages);
                }
            } elseif ($mime === 'application/pdf' && ($refusal = PdfActiveContent::check($intake['stream'])) !== null) {
                throw $refusal;
            }

            return [$this->keep($path, $intake, $mime, $originalName, $ownerPersonId, $uploadedBy, isAsItCame: true), $pages];
        } finally {
            fclose($intake['stream']);
        }
    }

    /**
     * A file the server made itself (prescription PDF, export, recording track): the type is declared by our code,
     * so no upload type or size rule applies. A picture whose place a page keeps comes with its size in whole pixels, both
     * sides or none.
     *
     * @param  string|resource  $content
     * @param  bool  $isAsItCame  these are the bytes somebody else sent, so they are scanned like an upload
     */
    public function storeGenerated(
        ObjectPath $path,
        mixed $content,
        string $mime,
        ?string $name = null,
        ?string $ownerPersonId = null,
        ?string $createdBy = null,
        ?int $widthPx = null,
        ?int $heightPx = null,
        bool $isAsItCame = false,
    ): StoredFile {
        if (preg_match('~^[a-z]+/[a-z0-9.+-]+$~', $mime) !== 1) {
            throw new InvalidArgumentException("not a media type: {$mime}");
        }

        $intake = $this->intake($content, null);
        try {
            return $this->keep($path, $intake, $mime, $name, $ownerPersonId, $createdBy, $widthPx, $heightPx, $isAsItCame);
        } finally {
            fclose($intake['stream']);
        }
    }

    /** The whole plain content. For big files prefer chunks() or serve(). */
    public function read(StoredFile $file): string
    {
        return implode('', iterator_to_array($this->chunks($file), false));
    }

    /**
     * The plain content, chunk by chunk (opened, when we sealed it).
     *
     * @return Generator<int, string>
     *
     * @throws FileUnavailable deleted (at once), or changed or damaged (while reading)
     * @throws FileNotChecked the scanner has not found it clean
     */
    public function chunks(StoredFile $file): Generator
    {
        if ($file->isDeleted()) {
            throw FileUnavailable::deleted($file->id);
        }
        $this->assertMayLeave($file);

        return $this->readChunks($file);
    }

    /**
     * The plain content of a file nobody has found clean yet: for the scanner, and for the trial of a restore, which compares and throws away.
     * Never for anything a person or another program gets (tests/Architecture/FileDoorsTest.php).
     *
     * @return Generator<int, string>
     */
    public function inspect(StoredFile $file): Generator
    {
        return $this->readChunks($file);
    }

    /**
     * Whether the file may be handed out now, for a page that is about to make a link. A file whose last look is too old is sent to the
     * scanner by this question and waits until then, a few seconds as a rule.
     */
    public function stateOf(StoredFile $file): ScanState
    {
        if (! array_key_exists('scan_state', $file->getAttributes())) {
            $this->takeScan($file);
        }
        $good = $this->scanAge->stillGood();
        $isOld = static fn (): bool => $file->scan_state === ScanState::Clean && $file->scan_signatures_at?->lessThan($good) !== false;
        if ($isOld()) {
            // At once, not after the commit: whoever asked may throw and roll back.
            ScanFileJob::dispatch($file->id);
            $this->takeScan($file);
        }

        return $isOld() ? ScanState::Waiting : $file->scan_state;
    }

    /** The name the person gave the file, or null. Shown to them; never logged (spec/03 section 8.6). */
    public function originalName(StoredFile $file): ?string
    {
        return $file->original_name_enc;
    }

    /**
     * Live files with the same content (Q: duplicate upload check), oldest first.
     *
     * @return Collection<int, StoredFile>
     */
    public function duplicates(string $sha256, ?Bucket $bucket = null, ?string $ownerPersonId = null): Collection
    {
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new InvalidArgumentException('sha256 must be 64 lowercase hex characters');
        }

        return StoredFile::query()
            ->whereRaw("sha256 = decode(?, 'hex')", [$sha256])
            ->whereNull('deleted_at')
            ->when($bucket !== null, fn ($query) => $query->where('bucket', $bucket?->value))
            ->when($ownerPersonId !== null, fn ($query) => $query->where('owner_person_id', $ownerPersonId))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * A short-lived signed link to a route of the calling module. That route must take a {file} parameter and
     * answer with serve(). Issue it only after the module's Policy check (and access log where the module needs one).
     *
     * $notAfter is for a right that ends at a fixed time (plan-WP-11 decision 14). It can only shorten the link: nothing
     * is served at that time or later, a later time changes nothing, and one that has come gives no link.
     *
     * @param  array<string, mixed>  $parameters  the route's other parameters
     *
     * @throws FileUnavailable the file was deleted, or $notAfter has come
     * @throws FileNotChecked the scanner has not found it clean
     */
    public function link(StoredFile $file, string $routeName, array $parameters = [], ?CarbonImmutable $notAfter = null): string
    {
        if ($file->isDeleted()) {
            throw FileUnavailable::deleted($file->id);
        }
        $this->assertMayLeave($file);

        $now = $this->clock->now();
        $expires = $now->addMinutes($this->settings->int('files.url_minutes'));
        if ($notAfter !== null) {
            // serve() still answers during the whole second written in the link: the last one it may name ends before
            // the second $notAfter falls in.
            $last = $notAfter->getTimestamp() - 1;
            if ($last < $now->getTimestamp()) {
                throw FileUnavailable::ended($file->id);
            }
            if ($last < $expires->getTimestamp()) {
                $expires = CarbonImmutable::createFromTimestampUTC($last);
            }
        }

        return $this->url->temporarySignedRoute($routeName, $expires, ['file' => $file->id] + $parameters);
    }

    /**
     * The link for a page, or the word why there is none: `waiting` or `refused`. The word is there only when the scanner stands in the
     * way, and a refused file says so after its content is gone too.
     *
     * @param  array<string, mixed>  $parameters
     * @return array{url: string|null, check?: string}
     *
     * @throws FileUnavailable as link()
     */
    public function linkOrCheck(StoredFile $file, string $routeName, array $parameters = [], ?CarbonImmutable $notAfter = null): array
    {
        $state = $this->stateOf($file);
        if ($state !== ScanState::Refused) {
            try {
                return ['url' => $this->link($file, $routeName, $parameters, $notAfter)];
            } catch (FileNotChecked $not) {
                $state = $not->state;
            }
        }

        return ['url' => null, 'check' => $state->value];
    }

    /**
     * Answers a link made by link(): checks the signature, the expiry (by the Clock), that the link names this file,
     * that the file still exists, then asks $authorize. Streams the plain content; recordings play inline only.
     *
     * @param  Closure(StoredFile): bool  $authorize
     *
     * @throws InvalidSignatureException 403: changed, expired or for another file
     * @throws AuthorizationException 403
     * @throws NotFoundHttpException 404: the file was deleted
     */
    public function serve(Request $request, StoredFile $file, Closure $authorize): StreamedResponse
    {
        $expires = $request->query('expires');
        $named = $request->route('file');
        $namedId = $named instanceof StoredFile ? $named->id : $named;

        if (! $this->url->hasCorrectSignature($request)
            || ! is_string($expires) || ! ctype_digit($expires)
            || $this->clock->now()->getTimestamp() > (int) $expires
            || $namedId !== $file->id) {
            throw new InvalidSignatureException;
        }
        if ($file->isDeleted()) {
            throw new NotFoundHttpException;
        }
        if ($authorize($file) !== true) {
            throw new AuthorizationException;
        }

        $chunks = $this->chunks($file);

        return new StreamedResponse(function () use ($chunks): void {
            foreach ($chunks as $chunk) {
                echo $chunk;
            }
        }, 200, [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->size_bytes,
            'Content-Disposition' => $this->disposition($file),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            // A served PDF or image can never run script in our origin.
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    /**
     * Sends a public-media file with no signature (plan-WP-09 decision 28): the brand logo, CMS pictures, doctor
     * photos. Only while $isPublicNow($file) answers exactly true, and only for a live file in public-media; anything
     * else is a 404, so a file that is not public looks like one that does not exist. Starts no session and sets no
     * cookie, so it works on a route outside the `web` group. `immutable` only when the caller asks (the logo, whose
     * file id changes with every save); a picture taken back then leaves every cache within $maxAgeSeconds.
     *
     * Read within the limits of core.files.public_read, and opened before the first header is sent: a storage that does
     * not answer is a 503 that no cache keeps, never half a picture with a day to live.
     *
     * @param  Closure(StoredFile): mixed  $isPublicNow  the caller's own rule
     *
     * @throws NotFoundHttpException 404
     * @throws ServiceUnavailableHttpException 503: the storage did not answer in time
     * @throws FileUnavailable the object is gone
     */
    public function servePublic(Request $request, StoredFile $file, Closure $isPublicNow, int $maxAgeSeconds, bool $immutable = false): StreamedResponse
    {
        if ($maxAgeSeconds < 0) {
            throw new InvalidArgumentException('servePublic: the cache time is never negative');
        }
        if (! self::isSmall($file) || $file->isDeleted() || $isPublicNow($file) !== true) {
            throw new NotFoundHttpException;
        }
        $this->assertMayLeave($file);

        $chunks = $this->readChunks($file, public: true);
        if (! $request->isMethod('HEAD')) {
            // Opens the object; the chunk that is read now is still the first one of the loop.
            $chunks->valid();
        }

        return new StreamedResponse(function () use ($chunks): void {
            foreach ($chunks as $chunk) {
                echo $chunk;
            }
        }, 200, [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->size_bytes,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
            'Cache-Control' => 'public, max-age='.$maxAgeSeconds.($immutable ? ', immutable' : ''),
        ]);
    }

    /**
     * The twin of servePublic() for somebody who is signed in: a cover or subtitles of a video that not everybody may see (plan-WP-23
     * decisions 24 and 29). $mayRead is asked every time and the answer is kept by nobody, so a video that was taken off is gone at
     * the next request. Never a film, a piece of one or a health file: those have a signed address (link(), playLink()).
     *
     * Only on a route that is behind the sign-in; the caller's $mayRead says which person may read which file.
     *
     * @param  Closure(StoredFile): mixed  $mayRead  the caller's own rule; anything but true is a no
     *
     * @throws NotFoundHttpException 404
     * @throws ServiceUnavailableHttpException 503: the storage did not answer in time
     * @throws FileUnavailable the object is gone
     */
    public function servePrivate(Request $request, StoredFile $file, Closure $mayRead): StreamedResponse
    {
        if (! self::isSmall($file) || $file->isDeleted() || $mayRead($file) !== true) {
            throw new NotFoundHttpException;
        }
        $this->assertMayLeave($file);

        $chunks = $this->readChunks($file, public: true);
        if (! $request->isMethod('HEAD')) {
            $chunks->valid();
        }

        return new StreamedResponse(function () use ($chunks): void {
            foreach ($chunks as $chunk) {
                echo $chunk;
            }
        }, 200, [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->size_bytes,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * The address under which play() plays this file, for anybody who holds it (plan-WP-10 decision 24a): signed for this
     * file only, without a host, alive for files.url_minutes and the $seconds the recording lasts, so a normal viewing
     * never runs out half way. Give it out only after the module's own check.
     *
     * @param  string  $routeName  a route with a {file} parameter that answers with play()
     */
    public function playLink(StoredFile $file, string $routeName, int $seconds): string
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException('playLink: a recording never lasts less than no time');
        }
        if (! self::isPlayed($file)) {
            throw new InvalidArgumentException("playLink: a file in {$file->bucket->value} is not played");
        }
        if ($file->isDeleted()) {
            throw FileUnavailable::deleted($file->id);
        }
        $this->assertMayLeave($file);

        $expires = $this->clock->now()->addMinutes($this->settings->int('files.url_minutes'))->addSeconds($seconds);

        return $this->url->temporarySignedRoute($routeName, $expires, ['file' => $file->id], absolute: false);
    }

    /**
     * Is the address of this request one of playLink(), whole and still alive? Asks no database and no storage, so the
     * middleware SignedPlayAddress asks it before the limiter counts; play() asks it again itself.
     *
     * @throws InvalidSignatureException 403: changed or expired
     */
    public function assertPlayLink(Request $request): void
    {
        $expires = $request->query('expires');
        if (! is_string($request->query('signature')) || ! is_string($expires) || ! ctype_digit($expires)
            || ! $this->url->hasCorrectSignature($request, absolute: false)
            || $this->clock->now()->getTimestamp() > (int) $expires) {
            throw new InvalidSignatureException;
        }
    }

    /**
     * Answers one request of a <video> element for an address of playLink(): one piece of at most PIECE_BYTES, never the
     * whole file. The address is checked before the database is asked, and $mayPlay is asked for every piece, so a
     * recording that was stopped stops here whatever its address still allows. Only the asked bytes leave the storage.
     *
     * 206 the piece; 400 no Range; 416 a Range outside the file, malformed or of several pieces.
     *
     * @param  Closure(StoredFile): mixed  $mayPlay  the caller's own rule; anything but true is a no
     *
     * @throws InvalidSignatureException 403: changed, expired or for another file
     * @throws AccessDeniedHttpException 403: another website plays our file
     * @throws NotFoundHttpException 404: unknown, deleted, of a bucket that is not played, or $mayPlay said no
     * @throws ServiceUnavailableHttpException 503: the storage did not answer in time (core.files.public_read)
     * @throws FileUnavailable the object is gone or shorter than its row says
     */
    public function play(Request $request, string $fileId, Closure $mayPlay): Response
    {
        $this->assertPlayLink($request);
        if ($request->headers->get('Sec-Fetch-Site') === 'cross-site') {
            throw new AccessDeniedHttpException;
        }

        $file = Str::isUuid($fileId) ? StoredFile::query()->find($fileId) : null;
        if ($file === null || $file->isDeleted() || ! self::isPlayed($file) || $mayPlay($file) !== true) {
            throw new NotFoundHttpException;
        }
        $this->assertMayLeave($file);

        // A Range counts on GET only (RFC 9110, 14.2).
        $header = $request->isMethod('GET') ? $request->headers->get('Range') : null;
        if ($header === null) {
            return new PlainResponse('', 400, ['Cache-Control' => 'private, no-store']);
        }
        $range = ByteRange::read($header, $file->size_bytes, self::PIECE_BYTES);
        if ($range === null) {
            return new PlainResponse('', 416, ['Cache-Control' => 'private, no-store', 'Content-Range' => "bytes */{$file->size_bytes}"]);
        }

        return new PlainResponse($this->readPiece($file, $range), 206, [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $range->length(),
            'Content-Range' => "bytes {$range->first}-{$range->last}/{$file->size_bytes}",
            'Accept-Ranges' => 'bytes',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    /**
     * Removes the object and marks the row deleted (the row stays: records point at it). Doing it twice is a no-op.
     * The object is removed inside the transaction, so a storage failure leaves the row live and readable.
     */
    public function delete(StoredFile $file, ?string $reason = null): void
    {
        $deletedAt = DB::transaction(function () use ($file, $reason) {
            $row = StoredFile::query()->whereKey($file->id)->lockForUpdate()->firstOrFail();
            if ($row->isDeleted()) {
                return $row->deleted_at;
            }

            $row->deleted_at = $this->clock->now();
            $row->save();
            $this->audit->audit('file.deleted', $row, ['deleted_at' => null], ['deleted_at' => $row->deleted_at], $reason);
            $this->disk($row->bucket)->delete($row->object_key);

            return $row->deleted_at;
        });

        $file->deleted_at = $deletedAt;
        $file->syncOriginalAttribute('deleted_at');
    }

    /**
     * The gate before every way out. What we made ourselves never changes its state (files_scan_moves), so only the others cost a question:
     * the row in the hand may be older than what the scanner said.
     */
    private function assertMayLeave(StoredFile $file): void
    {
        if (($file->getAttributes()['scan_state'] ?? null) === ScanState::NotNeeded->value) {
            return;
        }
        $this->takeScan($file);
        $state = $this->stateOf($file);
        if (! $state->mayLeave()) {
            throw new FileNotChecked($state, $file->id);
        }
    }

    /** What the database says about the scan, into the row in the hand. */
    private function takeScan(StoredFile $file): void
    {
        $now = StoredFile::query()->findOrFail($file->id, ['id', 'scan_state', 'scan_signatures_at']);
        $file->setRawAttributes([...$file->getAttributes(), ...$now->getAttributes()]);
        $file->syncOriginalAttributes(['scan_state', 'scan_signatures_at']);
    }

    /**
     * Copies the content to a private temp stream while counting, hashing and keeping the first bytes.
     * Stops as soon as the size limit is passed, so an oversize upload is never read to the end.
     *
     * @param  mixed  $content  UploadedFile, string or readable stream
     * @return array{stream: resource, size: int, sha256: string, head: string}
     */
    private function intake(mixed $content, ?int $maxMb): array
    {
        [$source, $owned] = match (true) {
            $content instanceof UploadedFile => [$this->open($content), true],
            is_string($content) => [$this->memory($content), true],
            is_resource($content) => [$content, false],
            default => throw new InvalidArgumentException('file content must be an UploadedFile, a string or a stream'),
        };

        $copy = fopen('php://temp/maxmemory:'.self::MEMORY_BYTES, 'w+b');
        if ($copy === false) {
            throw new RuntimeException('could not open a temp stream');
        }
        $hash = hash_init('sha256');
        $size = 0;
        $head = '';

        try {
            while (! feof($source)) {
                $read = fread($source, self::CHUNK);
                if ($read === false || $read === '') {
                    break;
                }
                $size += strlen($read);
                if ($maxMb !== null && $size > $maxMb * self::MB) {
                    throw FileRefused::size($maxMb);
                }
                hash_update($hash, $read);
                if (strlen($head) < ContentType::HEAD_BYTES) {
                    $head .= substr($read, 0, ContentType::HEAD_BYTES - strlen($head));
                }
                if (fwrite($copy, $read) !== strlen($read)) {
                    throw new RuntimeException('writing a temp stream failed');
                }
            }
        } catch (Throwable $e) {
            fclose($copy);
            throw $e;
        } finally {
            if ($owned) {
                fclose($source);
            }
        }

        rewind($copy);

        return ['stream' => $copy, 'size' => $size, 'sha256' => hash_final($hash), 'head' => $head];
    }

    /**
     * Writes the object, then the row and its audit entry in one transaction. If the row fails, the object goes.
     *
     * @param  array{stream: resource, size: int, sha256: string, head: string}  $intake
     */
    private function keep(
        ObjectPath $path,
        array $intake,
        string $mime,
        ?string $originalName,
        ?string $ownerPersonId,
        ?string $uploadedBy,
        ?int $widthPx = null,
        ?int $heightPx = null,
        bool $isAsItCame = false,
    ): StoredFile {
        $now = $this->clock->now();
        // The id of a public file stands in its address for ever: it must not tell when somebody uploaded it.
        $isPublic = in_array($path->bucket, [Bucket::PublicMedia, Bucket::HealthVideos], true);
        $id = strtolower((string) ($isPublic ? Str::uuid() : Str::uuid7($now)));
        $key = $path->key($id, $now);
        $encryption = $path->bucket->encryption();
        $owner = $this->owner($path, $ownerPersonId);

        $body = $intake['stream'];
        $sealed = null;
        $wrapped = null;
        if ($encryption->isOurs()) {
            $dataKey = $encryption === Encryption::Pieces ? PieceCipher::newKey() : EnvelopeCipher::newKey();
            $wrapped = $this->encrypter->encryptString(base64_encode($dataKey));
            $sealed = fopen('php://temp/maxmemory:'.self::MEMORY_BYTES, 'w+b');
            if ($sealed === false) {
                throw new RuntimeException('could not open a temp stream');
            }
            rewind($body);
            if ($encryption === Encryption::Pieces) {
                PieceCipher::encrypt($body, $sealed, $dataKey, $id, $intake['size']);
            } else {
                EnvelopeCipher::encrypt($body, $sealed, $dataKey, $id);
            }
            sodium_memzero($dataKey);
            $body = $sealed;
        }

        $disk = $this->disk($path->bucket);
        try {
            rewind($body);
            $disk->writeStream($key, $body, [
                'ContentType' => $encryption->isOurs() ? 'application/octet-stream' : $mime,
            ]);
        } finally {
            if ($sealed !== null) {
                fclose($sealed);
            }
        }

        try {
            return DB::transaction(function () use ($id, $path, $key, $mime, $intake, $encryption, $wrapped, $originalName, $owner, $uploadedBy, $widthPx, $heightPx, $isAsItCame, $now): StoredFile {
                $file = new StoredFile;
                $file->id = $id;
                $file->bucket = $path->bucket;
                $file->object_key = $key;
                $file->mime = $mime;
                $file->size_bytes = $intake['size'];
                $file->width_px = $widthPx;
                $file->height_px = $heightPx;
                $file->sha256 = $intake['sha256'];
                $file->encryption = $encryption;
                $file->wrapped_data_key = $wrapped;
                $file->original_name_enc = $originalName;
                $file->owner_person_id = $owner;
                $file->uploaded_by = $uploadedBy;
                $file->scan_state = $isAsItCame ? ScanState::Waiting : ScanState::NotNeeded;
                $file->scan_next_at = $isAsItCame ? $now->utc() : null;
                $file->save();

                $this->audit->audit('file.stored', $file, after: [
                    'bucket' => $path->bucket->value,
                    'object_key' => $key,
                    'mime' => $mime,
                    'size_bytes' => $intake['size'],
                    'sha256' => $intake['sha256'],
                    'encryption' => $encryption->value,
                    'owner_person_id' => $owner,
                    'uploaded_by' => $uploadedBy,
                    'original_name' => $originalName,
                ]);
                if ($isAsItCame) {
                    ScanFileJob::dispatch($id)->afterCommit();
                }

                return $file;
            });
        } catch (Throwable $e) {
            // A failed clean-up is reported, never allowed to hide the real error.
            rescue(fn () => $disk->delete($key));
            throw $e;
        }
    }

    /**
     * @param  bool  $public  read for anybody: within the limits of core.files.public_read
     * @return Generator<int, string>
     */
    private function readChunks(StoredFile $file, bool $public = false): Generator
    {
        try {
            $stream = $this->disk($file->bucket, $public)->readStream($file->object_key);
        } catch (FilesystemException $e) {
            if ($public && $e->getPrevious() instanceof S3Exception && self::isNoAnswer($e->getPrevious())) {
                throw self::notNow($file, $e);
            }
            $stream = null;
        }
        if (! is_resource($stream)) {
            throw FileUnavailable::damaged($file->id, 'object missing from storage');
        }

        try {
            if ($file->encryption->isOurs()) {
                $dataKey = $this->unwrap($file);
                try {
                    yield from $file->encryption === Encryption::Pieces
                        ? PieceCipher::decrypt($stream, $dataKey, $file->id, $file->size_bytes)
                        : EnvelopeCipher::decrypt($stream, $dataKey, $file->id);
                } finally {
                    sodium_memzero($dataKey);
                }

                return;
            }

            while (! feof($stream)) {
                $read = fread($stream, self::CHUNK);
                if ($read === false || $read === '') {
                    break;
                }
                yield $read;
            }
        } finally {
            fclose($stream);
        }
    }

    /** In a bucket that is only played, and stored so that a piece can be read without the rest. */
    /** A picture of the public store, or the subtitles of a health video: sent whole. Never a film, a piece of one or a health file. */
    private static function isSmall(StoredFile $file): bool
    {
        return $file->bucket === Bucket::PublicMedia || ($file->bucket === Bucket::HealthVideos && $file->mime === 'text/vtt');
    }

    private static function isPlayed(StoredFile $file): bool
    {
        return $file->bucket->isStreamOnly() && $file->encryption !== Encryption::Envelope;
    }

    /** The plain bytes of a range. Of a sealed file the one or two pieces under it are read and opened, never the rest. */
    private function readPiece(StoredFile $file, ByteRange $range): string
    {
        if ($file->encryption !== Encryption::Pieces) {
            return $this->readObject($file, $range->first, $range->last);
        }

        $sealed = $this->readObject($file, ...PieceCipher::objectRange($file->size_bytes, $range->first, $range->last));
        $dataKey = $this->unwrap($file);
        try {
            return PieceCipher::open($sealed, $dataKey, $file->id, $file->size_bytes, $range->first, $range->last);
        } finally {
            sodium_memzero($dataKey);
        }
    }

    /** These bytes and no others from the storage: Flysystem reads whole objects only, so the S3 client is asked itself. */
    private function readObject(StoredFile $file, int $first, int $last): string
    {
        $disk = $this->disk($file->bucket, public: true);
        if (! $disk instanceof AwsS3V3Adapter) {
            throw new LogicException('play() reads pieces from an S3 disk only');
        }

        try {
            $answer = $disk->getClient()->getObject([
                'Bucket' => $file->bucket->s3Name(),
                'Key' => $disk->path($file->object_key),
                'Range' => "bytes={$first}-{$last}",
            ]);
        } catch (S3Exception $e) {
            throw match (true) {
                self::isNoAnswer($e) => self::notNow($file, $e),
                in_array($e->getStatusCode(), [404, 416], true) => FileUnavailable::damaged($file->id, 'object missing from storage or shorter than its row'),
                default => $e,
            };
        }

        $piece = (string) $answer['Body'];
        // Checked before a byte is sent: a storage that ignores the range, or a cut object, must not pass as this piece.
        if (($answer['@metadata']['statusCode'] ?? null) !== 206 || strlen($piece) !== $last - $first + 1) {
            throw FileUnavailable::damaged($file->id, 'the storage gave other bytes than asked for');
        }

        return $piece;
    }

    /** Not reached, too slow, broken off half way (a connection error too, whatever status came first), or out of order. */
    private static function isNoAnswer(S3Exception $e): bool
    {
        return $e->isConnectionError() || $e->getStatusCode() >= 500;
    }

    /** What the visitor gets then: "try again". The log names the file, never the address, which may be signed. */
    private static function notNow(StoredFile $file, Throwable $why): ServiceUnavailableHttpException
    {
        Log::warning('files: the storage did not answer a public read in time', ['file' => $file->id, 'bucket' => $file->bucket->value]);

        return new ServiceUnavailableHttpException(previous: $why);
    }

    private function unwrap(StoredFile $file): string
    {
        $wrapped = $file->wrapped_data_key ?? throw FileUnavailable::damaged($file->id, 'no data key');
        $key = base64_decode($this->encrypter->decryptString($wrapped), true);

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES
            ? $key
            : throw FileUnavailable::damaged($file->id, 'data key has the wrong shape');
    }

    private function owner(ObjectPath $path, ?string $ownerPersonId): ?string
    {
        $ownerPersonId = $ownerPersonId === null ? null : strtolower($ownerPersonId);
        if ($path->ownerPersonId !== null && $ownerPersonId !== null && $ownerPersonId !== $path->ownerPersonId) {
            throw new InvalidArgumentException('owner person differs from the person in the object path');
        }

        return $path->ownerPersonId ?? $ownerPersonId;
    }

    private function disposition(StoredFile $file): string
    {
        if ($file->bucket->isStreamOnly()) {
            return 'inline';
        }

        // The person's base name, but the extension of the real type: a PNG named report.html downloads as report.png.
        $base = pathinfo(str_replace(['/', '\\'], '_', $this->originalName($file) ?? ''), PATHINFO_FILENAME);
        $name = (trim($base, ' .') === '' ? 'file' : $base).'.'.self::extension($file->mime);
        $fallback = preg_replace('/[^A-Za-z0-9 ._-]/', '_', Str::ascii($name));

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, is_string($fallback) ? $fallback : 'file');
    }

    private static function extension(string $mime): string
    {
        return self::EXTENSIONS[$mime] ?? MimeTypes::getDefault()->getExtensions($mime)[0] ?? 'bin';
    }

    /** @param  bool  $public  with the limits of core.files.public_read and no silent second try */
    private function disk(Bucket $bucket, bool $public = false): Filesystem
    {
        return $this->disks->of($bucket->value, $public);
    }

    /** @return resource */
    private function open(UploadedFile $file)
    {
        $path = $file->getRealPath();
        $stream = $path === false ? false : fopen($path, 'rb');

        return $stream !== false ? $stream : throw new RuntimeException('could not read the uploaded file');
    }

    /** @return resource */
    private function memory(string $content)
    {
        $stream = fopen('php://temp/maxmemory:'.self::MEMORY_BYTES, 'w+b');
        if ($stream === false || fwrite($stream, $content) !== strlen($content)) {
            throw new RuntimeException('could not buffer the file content');
        }
        rewind($stream);

        return $stream;
    }
}
