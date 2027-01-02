<?php

declare(strict_types=1);

use App\Core\Files\Bucket;
use App\Core\Files\Encryption;
use App\Core\Files\ObjectPath;
use Carbon\CarbonImmutable;

const PATH_PERSON = '0193f2a0-0000-7000-8000-000000000001';
const PATH_FILE = '0193f2a0-0000-7000-8000-0000000000ff';
const PATH_OTHER = '0193f2a0-0000-7000-8000-000000000002';
const PATH_THIRD = '0193f2a0-0000-7000-8000-000000000003';

it('builds the object keys of spec/01 section 9.1 from ids and the UTC date only', function (ObjectPath $path, Bucket $bucket, string $key): void {
    // 31 Jan 23:30 in UTC is already 1 Feb in Dhaka: the key follows the stored (UTC) time.
    $at = CarbonImmutable::parse('2027-01-31 23:30:00', 'UTC');

    expect($path->bucket)->toBe($bucket)
        ->and($path->key(PATH_FILE, $at))->toBe($key);
})->with([
    'vault' => [fn () => ObjectPath::vault(PATH_PERSON), Bucket::Vault, 'persons/'.PATH_PERSON.'/2027/01/'.PATH_FILE],
    'vault page' => [fn () => ObjectPath::vaultPage(PATH_PERSON), Bucket::Vault, 'persons/'.PATH_PERSON.'/pages/2027/01/'.PATH_FILE],
    'prescription' => [fn () => ObjectPath::prescription(PATH_OTHER, 3), Bucket::ClinicalDocs, 'prescriptions/'.PATH_OTHER.'/v3/'.PATH_FILE.'.pdf'],
    'invoice' => [fn () => ObjectPath::invoice(), Bucket::ClinicalDocs, 'invoices/2027/01/'.PATH_FILE.'.pdf'],
    'health video source' => [fn () => ObjectPath::healthVideoSource(PATH_OTHER), Bucket::HealthVideos, 'videos/'.PATH_OTHER.'/source/'.PATH_FILE],
    // plan-WP-10 decisions 24a and 24b: one MP4 file for each stream, and the cover in the public bucket.
    'health video stream' => [fn () => ObjectPath::healthVideoRendition(PATH_OTHER, 'low_data'), Bucket::HealthVideos, 'videos/'.PATH_OTHER.'/low_data/'.PATH_FILE.'.mp4'],
    'health video cover' => [fn () => ObjectPath::healthVideoCover(PATH_OTHER), Bucket::PublicMedia, 'video-covers/'.PATH_OTHER.'/'.PATH_FILE],
    'copy of a health video cover' => [fn () => ObjectPath::healthVideoCoverVariant(PATH_OTHER, 480), Bucket::PublicMedia, 'video-cover-variants/'.PATH_OTHER.'/w480'],
    'export' => [fn () => ObjectPath::export(PATH_OTHER), Bucket::Exports, 'exports/'.PATH_OTHER.'/'.PATH_FILE],
    'staging' => [fn () => ObjectPath::staging(PATH_PERSON, PATH_OTHER), Bucket::Staging, 'uploads/'.PATH_PERSON.'/'.PATH_OTHER.'/'.PATH_FILE],
    'cms' => [fn () => ObjectPath::cms(PATH_OTHER), Bucket::PublicMedia, 'cms/'.PATH_OTHER.'/'.PATH_FILE],
    'brand' => [fn () => ObjectPath::brand(), Bucket::PublicMedia, 'brand/'.PATH_FILE],
    // plan-WP-09 decision 44: a CMS picture has no entry id when it is uploaded.
    'cms image' => [fn () => ObjectPath::cmsImage(), Bucket::PublicMedia, 'cms/images/'.PATH_FILE],
    'recording track' => [
        fn () => ObjectPath::recordingTrack(PATH_PERSON, PATH_OTHER, PATH_THIRD, 'audio', 'EG_abc-123', 'ogg'),
        Bucket::Recordings,
        'consults/'.PATH_PERSON.'/'.PATH_OTHER.'/'.PATH_THIRD.'/audio-EG_abc-123-'.PATH_FILE.'.ogg',
    ],
]);

it('takes the owner from a vault path', function (): void {
    expect(ObjectPath::vault(strtoupper(PATH_PERSON))->ownerPersonId)->toBe(PATH_PERSON)
        ->and(ObjectPath::vaultPage(strtoupper(PATH_PERSON))->ownerPersonId)->toBe(PATH_PERSON)
        ->and(ObjectPath::export(PATH_OTHER)->ownerPersonId)->toBeNull();
});

it('refuses anything that is not a uuid where an id goes, so no path trick reaches a key', function (Closure $make): void {
    expect($make)->toThrow(InvalidArgumentException::class);
})->with([
    'dot dot' => [fn () => ObjectPath::vault('../../etc/passwd')],
    'dot dot in a page' => [fn () => ObjectPath::vaultPage('../../etc/passwd')],
    'name as id' => [fn () => ObjectPath::export('my report.pdf')],
    'bad file id' => [fn () => ObjectPath::brand()->key('x/../y', CarbonImmutable::parse('2027-01-01'))],
    'egress id with a slash' => [fn () => ObjectPath::recordingTrack(PATH_PERSON, PATH_OTHER, PATH_THIRD, 'audio', 'a/b', 'ogg')],
    'unknown track kind' => [fn () => ObjectPath::recordingTrack(PATH_PERSON, PATH_OTHER, PATH_THIRD, 'screen', 'EG1', 'ogg')],
    'unknown extension' => [fn () => ObjectPath::recordingTrack(PATH_PERSON, PATH_OTHER, PATH_THIRD, 'audio', 'EG1', 'exe')],
    'version zero' => [fn () => ObjectPath::prescription(PATH_OTHER, 0)],
]);

it('encrypts the health buckets per file and leaves only public media plain', function (): void {
    $byBucket = collect(Bucket::cases())->mapWithKeys(fn (Bucket $b) => [$b->value => $b->encryption()]);

    expect($byBucket->all())->toBe([
        'vault' => Encryption::Envelope,
        'clinical-docs' => Encryption::Envelope,
        'recordings' => Encryption::Pieces,
        'replay-cache' => Encryption::Pieces,
        'staging' => Encryption::Bucket,
        'exports' => Encryption::Envelope,
        'public-media' => Encryption::None,
        'backups' => Encryption::Bucket,
        'health-videos' => Encryption::Bucket,
    ])->and(Bucket::Recordings->isStreamOnly())->toBeTrue()
        ->and(Bucket::ReplayCache->isStreamOnly())->toBeTrue()
        ->and(Bucket::HealthVideos->isStreamOnly())->toBeTrue()
        ->and(Bucket::Vault->isStreamOnly())->toBeFalse();
});
