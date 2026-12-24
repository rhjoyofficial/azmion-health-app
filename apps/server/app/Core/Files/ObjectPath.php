<?php

declare(strict_types=1);

namespace App\Core\Files;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Where a new object goes: the bucket and the object key pattern of spec/01 section 9.1. Keys are built only from
 * our own ids, the file id and the date, never from a name a person typed (spec/03 section 8.5 step 5), and every
 * id is checked to be a uuid, so no "../" or other path trick can reach a key.
 */
final class ObjectPath
{
    private function __construct(
        public readonly Bucket $bucket,
        private readonly string $pattern,
        public readonly ?string $ownerPersonId = null,
    ) {}

    /** A person's vault upload: persons/{personId}/{yyyy}/{mm}/{fileId}. */
    public static function vault(string $personId): self
    {
        return new self(Bucket::Vault, 'persons/'.self::id($personId).'/{yyyy}/{mm}/{fileId}', self::id($personId));
    }

    /**
     * persons/{personId}/pages/{yyyy}/{mm}/{fileId}: a page or a kept original PDF of an upload, written by the Vault module
     * only (plan-WP-18 decision 9). Its sweep deletes files nobody names under this prefix, so no other module stores here.
     */
    public static function vaultPage(string $personId): self
    {
        return new self(Bucket::Vault, 'persons/'.self::id($personId).'/pages/{yyyy}/{mm}/{fileId}', self::id($personId));
    }

    /** prescriptions/{prescriptionId}/v{n}/{fileId}.pdf */
    public static function prescription(string $prescriptionId, int $version): self
    {
        if ($version < 1) {
            throw new InvalidArgumentException("prescription version must be 1 or more, got {$version}");
        }

        return new self(Bucket::ClinicalDocs, 'prescriptions/'.self::id($prescriptionId)."/v{$version}/{fileId}.pdf");
    }

    /** invoices/{yyyy}/{mm}/{fileId}.pdf */
    public static function invoice(): self
    {
        return new self(Bucket::ClinicalDocs, 'invoices/{yyyy}/{mm}/{fileId}.pdf');
    }

    /** consults/{consultId}/{callSessionId}/{participantId}/{trackKind}-{egressId}.{ext} (one object per track, F10). */
    public static function recordingTrack(
        string $consultId,
        string $callSessionId,
        string $participantId,
        string $trackKind,
        string $egressId,
        string $extension,
    ): self {
        if (! in_array($trackKind, ['audio', 'video'], true)) {
            throw new InvalidArgumentException("track kind must be audio or video, got {$trackKind}");
        }
        if (! in_array($extension, ['ogg', 'webm', 'mp4'], true)) {
            throw new InvalidArgumentException("recording extension must be ogg, webm or mp4, got {$extension}");
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,100}$/', $egressId) !== 1) {
            throw new InvalidArgumentException('egress id holds characters a key may not use');
        }

        return new self(Bucket::Recordings, sprintf(
            'consults/%s/%s/%s/%s-%s.%s',
            self::id($consultId), self::id($callSessionId), self::id($participantId), $trackKind, $egressId, $extension,
        ));
    }

    /** exports/{exportJobId}/{fileId} */
    public static function export(string $exportJobId): self
    {
        return new self(Bucket::Exports, 'exports/'.self::id($exportJobId).'/{fileId}');
    }

    /** uploads/{userId}/{uploadSessionId}/{fileId}: a large PDF waiting for reduce, preview and confirm (FR-VLT-01). */
    public static function staging(string $userId, string $uploadSessionId): self
    {
        return new self(Bucket::Staging, 'uploads/'.self::id($userId).'/'.self::id($uploadSessionId).'/{fileId}');
    }

    /** cms/{entryId}/{fileId}: website images (public content only). */
    public static function cms(string $entryId): self
    {
        return new self(Bucket::PublicMedia, 'cms/'.self::id($entryId).'/{fileId}');
    }

    /**
     * cms/images/{fileId}: a website picture uploaded before any entry names it (plan-WP-09 decision 44). Only a key of
     * exactly this shape is a CMS original (`Admin\Actions\LiveCmsImage`); WP-10's copies live under another prefix.
     */
    public static function cmsImage(): self
    {
        return new self(Bucket::PublicMedia, 'cms/images/{fileId}');
    }

    /** Source upload of a health video (CR-11); the two HLS renditions are written by the transcoder WP. */
    public static function healthVideoSource(string $videoId): self
    {
        return new self(Bucket::HealthVideos, 'videos/'.self::id($videoId).'/source/{fileId}');
    }

    /** brand/{fileId}: logo (FR-ADM-09). */
    public static function brand(): self
    {
        return new self(Bucket::PublicMedia, 'brand/{fileId}');
    }

    /**
     * identity-evidence/{evidenceId}/{fileId}: the ID photo of a guest's lost-number request (plan-WP-08 decision 37). It
     * has no owner on purpose: it was sent by a stranger ABOUT an account, so it is in no list, export or erasure of it.
     */
    public static function identityEvidence(string $evidenceId): self
    {
        return new self(Bucket::Vault, 'identity-evidence/'.self::id($evidenceId).'/{fileId}');
    }

    /**
     * doctor-credentials/{doctorId}/{fileId}: a document of a doctor's application or renewal (plan-WP-11 decision 13),
     * envelope-encrypted like every vault file. It has no owner person: it is not part of anyone's health record.
     */
    public static function doctorCredential(string $doctorId): self
    {
        return new self(Bucket::Vault, 'doctor-credentials/'.self::id($doctorId).'/{fileId}');
    }

    /** doctors/{doctorId}/{fileId}: a doctor's photo and its small copy (plan-WP-11 decision 18). */
    public static function doctorPhoto(string $doctorId): self
    {
        return new self(Bucket::PublicMedia, 'doctors/'.self::id($doctorId).'/{fileId}');
    }

    /** The object key for one file. Dates are UTC, like every stored time. */
    public function key(string $fileId, CarbonImmutable $at): string
    {
        $at = $at->utc();

        return strtr($this->pattern, [
            '{fileId}' => self::id($fileId),
            '{yyyy}' => $at->format('Y'),
            '{mm}' => $at->format('m'),
        ]);
    }

    private static function id(string $id): string
    {
        return Str::isUuid($id) ? strtolower($id) : throw new InvalidArgumentException('object keys take uuids only');
    }
}
