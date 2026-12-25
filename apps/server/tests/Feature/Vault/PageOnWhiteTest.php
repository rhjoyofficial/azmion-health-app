<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Modules\Vault\Actions\Uploads\StoreUploadPage;
use App\Modules\Vault\Models\UploadSession;
use Tests\Support\ContentFixtures;
use Tests\Support\UploadPictures;
use Tests\Support\VaultFixtures;

/*
 * Review of the uploads, finding 5: words that a drawing program only made see-through are still in the file, in colours nobody
 * sees. A page of the vault is laid on white before it is stored.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    $this->upload = UploadSession::factory()->create(['target_bytes' => 1024 * 1024]);
    $this->actingAs($this->upload->user);
});

afterEach(fn () => ContentFixtures::removeObjects());

/** A PNG with a red part that is fully see-through and a dark part that is solid. */
function powPicture(): string
{
    $image = imagecreatetruecolor(400, 300);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefilledrectangle($image, 0, 0, 399, 299, (int) imagecolorallocatealpha($image, 255, 255, 255, 127));
    imagefilledrectangle($image, 100, 100, 200, 200, (int) imagecolorallocatealpha($image, 200, 10, 10, 127));
    imagefilledrectangle($image, 250, 100, 350, 200, (int) imagecolorallocatealpha($image, 20, 20, 20, 0));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * A palette PNG of blocks of 10 px in three colours, with a see-through red square. Small as it is sent, larger once the server
 * writes it in true colour, and smaller again at 0.8 of its size, where a block is 8 px.
 */
function powBlocks(): string
{
    $image = imagecreate(1300, 700);
    $hidden = (int) imagecolorallocatealpha($image, 200, 10, 10, 127);
    $colours = [(int) imagecolorallocate($image, 20, 20, 20), (int) imagecolorallocate($image, 90, 90, 90), (int) imagecolorallocate($image, 240, 240, 240)];
    mt_srand(18);
    for ($y = 0; $y < 700; $y += 10) {
        for ($x = 0; $x < 1300; $x += 10) {
            imagefilledrectangle($image, $x, $y, $x + 9, $y + 9, $colours[mt_rand(0, 2)]);
        }
    }
    mt_srand();
    imagefilledrectangle($image, 100, 100, 199, 199, $hidden);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** The page as it is stored. */
function powStored(UploadSession $upload, int $pageNo, string $sent): GdImage
{
    $page = app(StoreUploadPage::class)->handle($upload, $pageNo, UploadPictures::upload($sent, 'a.png'));
    $image = imagecreatefromstring(app(FileStore::class)->read($page->file));

    return $image === false ? throw new RuntimeException('powStored: not a picture') : $image;
}

/** @return list<int> red, green, blue, alpha */
function powColour(GdImage $image, int $x, int $y): array
{
    return array_values(imagecolorsforindex($image, (int) imagecolorat($image, $x, $y)));
}

it('stores white where the picture was see-through, and what was seen as it was', function (): void {
    $sent = powPicture();
    expect(powColour(imagecreatefromstring($sent), 150, 150))->toBe([200, 10, 10, 127]); // the colour is really in what is sent

    $stored = powStored($this->upload, 1, $sent);

    expect(powColour($stored, 150, 150))->toBe([255, 255, 255, 0])
        ->and(powColour($stored, 10, 10))->toBe([255, 255, 255, 0])
        ->and(powColour($stored, 300, 150))->toBe([20, 20, 20, 0]);
});

it('does so too when the page is made smaller to fit', function (): void {
    $sent = powBlocks();
    $whole = powStored($this->upload, 1, $sent);
    $target = StoredFile::query()->sole()->size_bytes - 1;
    expect(strlen($sent))->toBeLessThanOrEqual($target);
    $this->upload->update(['target_bytes' => $target]);

    $smaller = powStored($this->upload, 2, $sent);

    expect([imagesx($whole), imagesx($smaller)])->toBe([1300, 1040])
        ->and(powColour($whole, 150, 150))->toBe([255, 255, 255, 0])
        ->and(powColour($smaller, 120, 120))->toBe([255, 255, 255, 0]);
});
