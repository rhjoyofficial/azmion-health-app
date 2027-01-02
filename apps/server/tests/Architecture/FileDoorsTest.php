<?php

declare(strict_types=1);

use Tests\Architecture\Support\SourceScan;

/*
 * plan-WP-25 decision 25: a file that is kept as it came goes to nobody before the scanner found it clean. That holds only while the
 * FileStore is the one door. So: nobody else opens a bucket, every way out of the store asks for the state, and whoever stores something new
 * says here why its bytes are ours.
 */

/** @return array<string, string> path below app/ => code without comments */
function fileDoorSources(): array
{
    $found = [];
    foreach (SourceScan::appFiles() as $file) {
        $path = (string) preg_replace('~^.*/app/(?=(Core|Http|Models|Modules|Providers)/)~', '', str_replace('\\', '/', $file));
        $code = '';
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
        }
        $found[$path] = $code;
    }

    return $found;
}

/** @return list<string> */
function fileDoorNaming(string $pattern): array
{
    $found = array_keys(array_filter(fileDoorSources(), fn (string $code): bool => preg_match($pattern, $code) === 1));
    sort($found);

    return $found;
}

test('only these open a bucket, and none of the others hands anything out', function (): void {
    expect(fileDoorNaming('~\bBucketDisks\b|\bStorage::|(?<!\$this)->readStream\(|->temporaryUrl\(~'))->toBe([
        'Core/CoreServiceProvider.php',                      // registers
        'Core/Files/Bucket.php',                             // the names
        'Core/Files/BucketDisks.php',
        'Core/Files/FileStore.php',                          // the door
        'Core/Files/Intake.php',                             // what the recorder brings, no row in `files`
        'Core/Health/Checks/StorageCheck.php',               // its own little file
        'Modules/Foundation/Backups/FilesCopy.php',          // copies the sealed object to the second place
        'Modules/Foundation/Console/RestoreCheckCommand.php', // points the store at the copies
    ]);
});

test('every way out of the store asks for the state of the scan', function (): void {
    $store = fileDoorSources()['Core/Files/FileStore.php'];
    preg_match_all('~(?:public|private) (?:static )?function (\w+)\((.*?)(?=\n    (?:public|private) |\n}\s*$)~s', $store, $parts, PREG_SET_ORDER);
    $bodies = array_column($parts, 2, 1);
    $opens = array_keys(array_filter($bodies, fn (string $body): bool => preg_match('~readChunks\(|readPiece\(|readObject\(|temporarySignedRoute\(~', $body) === 1));
    $asks = array_keys(array_filter($bodies, fn (string $body): bool => str_contains($body, 'assertMayLeave(')));
    sort($opens);

    expect($opens)->toBe(['chunks', 'inspect', 'link', 'play', 'playLink', 'readPiece', 'servePrivate', 'servePublic'])
        // readPiece() is private and behind play(), inspect() is for the two below.
        ->and(array_values(array_diff($opens, $asks)))->toBe(['inspect', 'readPiece']);
});

test('only the scan and the trial of a restore read a file that nobody has found clean', function (): void {
    expect(fileDoorNaming('~->inspect\(~'))->toBe(['Core/Files/Scan/FileScans.php', 'Modules/Foundation/Backups/RestoreCheck.php']);
});

test('only the store and the scan write the state', function (): void {
    expect(fileDoorNaming("~['\"]scan_(state|next_at|found|tries|signatures(_at)?)['\"]|scanned_at|->scan_\w+ = ~"))->toBe([
        'Core/Files/FileStore.php', 'Core/Files/Jobs/EndRefusedFilesJob.php', 'Core/Files/Models/StoredFile.php', 'Core/Files/Scan/FileScans.php',
    ]);
});

test('whoever keeps bytes as our own is known, and why they are', function (): void {
    $ours = [
        'Core/Files/FileStore.php' => 'the function itself',
        'Modules/Accounts/Actions/Moves/StartSupportNumberMove.php' => 'a photo, drawn again',
        'Modules/Accounts/Jobs/ExportDataJob.php' => 'a zip of ours; what it holds went through the door first',
        'Modules/Admin/Actions/CmsImageCopies.php' => 'copies of a picture, drawn again',
        'Modules/Admin/Actions/UploadBrandLogo.php' => 'a picture, drawn again',
        'Modules/Admin/Actions/UploadCmsImage.php' => 'a picture, drawn again',
        'Modules/Admin/Jobs/MakeReportFileJob.php' => 'a report of ours',
        'Modules/Calls/Actions/Recording/SealPiece.php' => 'the recorder is ours',
        'Modules/Calls/Actions/Watching/ComposeFilm.php' => 'put together from our recordings',
        'Modules/Doctors/Actions/Application/UploadCredential.php' => 'a picture, drawn again; its PDF goes through storePdf()',
        'Modules/Doctors/Support/DoctorPhotoFiles.php' => 'a picture, drawn again',
        'Modules/Education/Actions/Own/ChangeVideoCaptions.php' => 'subtitles, written anew line by line',
        'Modules/Education/Actions/StoreVideoCover.php' => 'a picture, drawn again',
        'Modules/Education/Actions/Upload/TakePiece.php' => 'a piece of a film: nobody gets it, only the film cutter (plan-WP-23 decision 9)',
        'Modules/Education/Jobs/CollectFilmJob.php' => 'a film of our cutter',
        'Modules/Education/Jobs/FetchFilmJob.php' => 'the film as it came: nobody gets it, only the film cutter',
        'Modules/Payments/Actions/Bank/ImportBankFile.php' => 'from the bank, and it says so: isAsItCame',
        'Modules/Payments/Actions/Papers/RenderPaper.php' => 'an invoice of ours',
        'Modules/Prescriptions/Actions/Paper/MakePaper.php' => 'a prescription of ours',
        'Modules/Vault/Actions/Uploads/StoreUploadPage.php' => 'a page, drawn again',
    ];

    expect(fileDoorNaming('~\bstoreGenerated\(~'))->toBe(array_keys($ours))
        ->and(fileDoorNaming('~isAsItCame: true~'))->toBe(['Core/Files/FileStore.php', 'Modules/Payments/Actions/Bank/ImportBankFile.php']);
});
