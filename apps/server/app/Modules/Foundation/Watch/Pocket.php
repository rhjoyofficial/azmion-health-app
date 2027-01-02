<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Watch;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * What the watch must know when the database is gone: whom to tell, with which words, and what it has told already. One sealed file on the
 * disk that all parts share; the watch writes it anew at every look, so a number that leaves the list leaves the file a minute later.
 *
 * @phpstan-type Phone array{to: string, service: string}
 * @phpstan-type Mail array{to: string, service: string, user_id: string}
 * @phpstan-type Told array{what: string, way: string, outcome: string, told_at: string, user_id?: string, phone_mask?: string}
 * @phpstan-type Away array{since: string, last: string, misses: int, rounds: int, fault: string, told: list<Told>}
 * @phpstan-type Inside array{phones: list<Phone>, mails: list<Mail>, repeat: int, sms: string, subject: string, body: string, told_at: string|null, away: Away|null}
 */
final readonly class Pocket
{
    public const string FILE = 'pocket';

    /** @return Inside|null null: it was never filled, or the key of the app is another one by now */
    public function open(): ?array
    {
        $path = self::path();
        if (! is_file($path)) {
            return null;
        }
        try {
            /** @var Inside $inside */
            $inside = json_decode(Crypt::decryptString(File::get($path)), true, flags: JSON_THROW_ON_ERROR);

            return $inside;
        } catch (DecryptException|\JsonException) {
            Log::error('The pocket of the watch cannot be read.');

            return null;
        }
    }

    /**
     * Written beside and then moved into its place: a full disk leaves the old one as it was.
     *
     * @param  Inside  $inside
     */
    public function close(array $inside): void
    {
        $path = self::path();
        File::ensureDirectoryExists(dirname($path), 0700);
        File::replace($path, Crypt::encryptString(json_encode($inside, JSON_THROW_ON_ERROR)), 0600);
    }

    private static function path(): string
    {
        return config()->string('health.watch.folder').'/'.self::FILE;
    }
}
