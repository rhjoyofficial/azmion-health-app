<?php

declare(strict_types=1);

namespace App\Core\Files;

/** spec/02 files.encryption. */
enum Encryption: string
{
    /** Per-file random data key (XChaCha20-Poly1305 secretstream), the key wrapped by the app key. */
    case Envelope = 'envelope';

    /**
     * The same, but every MB is sealed for itself, so a film can be played from the middle (PieceCipher). The key is wrapped by the
     * app key as well.
     */
    case Pieces = 'pieces';

    /** Only the storage's own server-side encryption. */
    case Bucket = 'bucket';

    /** Public content only (public-media). */
    case None = 'none';

    /** Sealed by us, with a key of the file's own. */
    public function isOurs(): bool
    {
        return $this === self::Envelope || $this === self::Pieces;
    }
}
