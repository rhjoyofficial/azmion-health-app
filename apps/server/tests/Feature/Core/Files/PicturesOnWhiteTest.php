<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Accounts\Models\PhoneChangeEvidence;
use App\Modules\Doctors\Models\DoctorCredentialFile;
use App\Modules\Doctors\Support\DoctorPhotoFiles;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplyFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\FlowsFixtures;
use Tests\Support\MoveFixtures;
use Tests\Support\PeopleFixtures;
use Tests\Support\UploadPictures;

/*
 * Second review of the uploads, N4: words that somebody only made see-through stay in a PNG, in colours nobody sees. The papers and
 * the photo of a doctor and the identity photo of a number move are laid on white, like the pages of the vault. The logo and the
 * pictures of the website keep their transparency: staff choose them, and there it is wanted.
 */

beforeEach(function (): void {
    AccessFixtures::boot();
});

afterEach(fn () => ContentFixtures::removeObjects());

/** Red, green, blue and alpha of the place that was see-through, and of the one that was solid. @return list<list<int>> */
function pwhColours(StoredFile $file): array
{
    $image = imagecreatefromstring(app(FileStore::class)->read($file));

    return array_map(fn (array $at): array => array_values(imagecolorsforindex($image, (int) imagecolorat($image, (int) (imagesx($image) * $at[0]), (int) (imagesy($image) * $at[1])))), [[0.3, 0.5], [0.7, 0.5]]);
}

function pwhExpectWhite(StoredFile $file): void
{
    [$hidden, $solid] = pwhColours($file);
    expect($file->mime)->toBe('image/png')
        ->and($hidden)->toBe([255, 255, 255, 0])
        ->and($solid)->toBe([20, 20, 20, 0]);
}

it('keeps nothing under a see-through part of a paper of a doctor', function (): void {
    ApplyFixtures::signIn(ApplyFixtures::applicant());

    ApplyFixtures::send('POST', '/console/application/credentials', ['type' => 'degree_certificate', 'files' => [ApplyFixtures::upload(UploadPictures::seeThrough(), 'scan.png')]])->assertStatus(303);

    expect(ApplyFixtures::errors())->toBe([]);
    pwhExpectWhite(StoredFile::query()->findOrFail(DoctorCredentialFile::query()->sole()->file_id));
});

it('keeps nothing under a see-through part of the photo of a doctor, nor of its small copy', function (): void {
    $doctor = ApplyFixtures::applicant();
    ApplyFixtures::signIn($doctor);

    ApplyFixtures::send('POST', '/console/application/photo', ['photo' => ApplyFixtures::upload(UploadPictures::seeThrough(), 'me.png')])->assertStatus(303);

    $photo = StoredFile::query()->findOrFail($doctor->refresh()->photo_file_id);
    pwhExpectWhite($photo);
    [$hidden] = pwhColours(app(DoctorPhotoFiles::class)->smallOf($photo) ?? throw new LogicException('no small copy'));
    expect(min(array_slice($hidden, 0, 3)))->toBeGreaterThan(250)->and($hidden[3])->toBe(0);
});

it('keeps nothing under a see-through part of the identity photo of a number move', function (): void {
    [$user] = PeopleFixtures::patient();

    MoveFixtures::submit('api', MoveFixtures::ticket(FlowsFixtures::phone()), MoveFixtures::form($user), MoveFixtures::photo(UploadPictures::seeThrough(), 'nid.png'))->assertStatus(202);

    pwhExpectWhite(StoredFile::query()->findOrFail(PhoneChangeEvidence::query()->sole()->file_id));
});
