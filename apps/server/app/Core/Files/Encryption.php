<?php

declare(strict_types=1);

namespace App\Core\Files;

/** spec/02 files.encryption. */
enum Encryption: string
{
    /** Per-file random data key (XChaCha20-Poly1305 secretstream), the key wrapped by the app key. */
    case Envelope = 'envelope';

    /** Only the storage's own server-side encryption. */
    case Bucket = 'bucket';

    /** Public content only (public-media). */
    case None = 'none';
}
