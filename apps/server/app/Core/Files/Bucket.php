<?php

declare(strict_types=1);

namespace App\Core\Files;

use LogicException;

/**
 * Our storage buckets (spec/02 files.bucket, spec/01 section 9.1). The S3 bucket behind each name comes from
 * config core.files.buckets, so a move to another host or a Bangladesh server is configuration only (FR-FND-10).
 */
enum Bucket: string
{
    case Vault = 'vault';
    case ClinicalDocs = 'clinical-docs';
    case Recordings = 'recordings';
    case ReplayCache = 'replay-cache';
    case Staging = 'staging';
    case Exports = 'exports';
    case PublicMedia = 'public-media';
    case Backups = 'backups';
    case HealthVideos = 'health-videos';

    /**
     * How a new object in this bucket is encrypted, per spec/01 section 9.1: uploaded health files, prescriptions, invoices
     * (plan-WP-13 decision 36: made once and kept, never drawn again) and exports get a data key of their own. Bucket
     * leaves it to the storage, and ours does nothing: Garage answers 501 to every question about encryption (plan-WP-16 decision 27).
     * So the first recording (WP-16b) must be sealed by us before it is kept; only public-media may lie open.
     */
    public function encryption(): Encryption
    {
        return match ($this) {
            self::Vault, self::ClinicalDocs, self::Exports => Encryption::Envelope,
            self::PublicMedia => Encryption::None,
            self::Recordings, self::ReplayCache, self::Staging, self::Backups, self::HealthVideos => Encryption::Bucket,
        };
    }

    /** Recordings and health videos are played, never downloaded (spec/01 section 9.1, FR-CALL-09, CR-11). */
    public function isStreamOnly(): bool
    {
        return $this === self::Recordings || $this === self::HealthVideos;
    }

    public function s3Name(): string
    {
        $name = config("core.files.buckets.{$this->value}");

        return is_string($name) && $name !== ''
            ? $name
            : throw new LogicException("core.files.buckets.{$this->value} is not configured");
    }
}
