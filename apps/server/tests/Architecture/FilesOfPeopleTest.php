<?php

declare(strict_types=1);

use App\Core\DataRights\PapersOutsideVault;
use App\Core\Files\Bucket;
use App\Core\Files\ObjectPath;
use App\Modules\Payments\DataRights\InvoicePapers;
use App\Modules\Prescriptions\DataRights\PrescriptionPapers;
use Illuminate\Support\Str;
use Tests\Architecture\Support\StoredPathScan;

/*
 * Every place a file can lie (ObjectPath) has an answer to two questions: does the copy of somebody's data carry it, and what becomes of it
 * when that person is deleted (spec/03 section 9.3). A signed prescription had none for its PDF: whoever had one got no copy, and their
 * deletion would have waited for ever. A new path, or a new class that stores a file for a person, answers here first and then in the code:
 * the copy takes files of the vault and what a PapersOutsideVault names, and a deletion stops for every other file of the person.
 */

/** Who stores a file for a person => what the copy does with it, and what the deletion does. Outside the vault also who names the file. */
const FILES_OF_PEOPLE = [
    'export by ExportDataJob' => ['copy' => 'no: it is the copy', 'deletion' => 'goes with accounts.requests'],
    'invoice by RenderPaper' => ['copy' => 'no: named with number, day and sum (MoneyCopy)', 'deletion' => 'stays with the invoice, retention.finance.years', 'named' => InvoicePapers::class],
    'prescription by MakePaper' => ['copy' => 'yes: the file of its vault item (VaultCopy)', 'deletion' => 'stays with the prescription, retention.health_records.years_after_last_activity', 'named' => PrescriptionPapers::class],
    'vault by SaveVoiceNote' => ['copy' => 'yes: with its booking (BookingCopy)', 'deletion' => 'stays with the booking, which is part of the health record (VaultSection, "another record names them")'],
    'vaultPage by AddOriginalPdf' => ['copy' => 'yes, once it is saved: with its vault item (VaultCopy)', 'deletion' => 'goes, unless a doctor or a lab rests on it (VaultSection)'],
    'vaultPage by StoreUploadPage' => ['copy' => 'yes, once it is saved: with its vault item (VaultCopy)', 'deletion' => 'goes, unless a doctor or a lab rests on it (VaultSection)'],
];

/** Paths whose files belong to no person in `files`, so neither question reaches them through the file: why that is right. */
const FILES_OF_NOBODY = [
    'bankFile' => 'the payments of many people from the payment company, office only',
    'brand' => 'our logo',
    'cms' => 'the website',
    'cmsImage' => 'the website',
    'cmsImageVariant' => 'the website',
    'doctorCredential' => 'the papers of a doctor, who is no patient in it: they go with the application',
    'doctorPhoto' => 'the public picture of a doctor',
    'healthVideoCaptions' => 'a public film',
    'healthVideoCover' => 'a public film',
    'healthVideoCoverVariant' => 'a public film',
    'healthVideoPiece' => 'a public film on its way',
    'healthVideoRendition' => 'a public film',
    'healthVideoSource' => 'a public film',
    'identityEvidence' => 'sent by a stranger about an account (plan-WP-08 decision 37)',
    'recordingCopy' => 'a copy for watching, gone after a day',
    'recordingTrack' => 'not in the copy, it goes through the recording request (spec/03 section 9.3); stays with the consult, retention.recordings.years (CallSection)',
    'staging' => 'nothing is stored there today',
];

/** Stored through a method of their own, so the scan cannot see the person: looked at by hand, none is given. */
const STORED_BY_HAND = ['healthVideoRendition by CollectFilmJob'];

/** @return array<string, ObjectPath> every path by its name, with sample ids */
function fop_all(): array
{
    $paths = [];
    foreach ((new ReflectionClass(ObjectPath::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (! $method->isStatic()) {
            continue;
        }
        $given = ['trackKind' => 'audio', 'extension' => 'ogg', 'egressId' => 'EG_1', 'kind' => 'standard'];
        $paths[$method->getName()] = $method->invokeArgs(null, array_map(static fn (ReflectionParameter $one): mixed => (string) $one->getType() === 'int'
            ? 1 : $given[$one->getName()] ?? (string) Str::uuid7(), $method->getParameters()));
    }
    ksort($paths);

    return $paths;
}

/** @return list<string> the paths under which a file always has a person */
function fop_always(): array
{
    return array_keys(array_filter(fop_all(), static fn (ObjectPath $path): bool => $path->ownerPersonId !== null));
}

function fop_bucket(string $name): Bucket
{
    return fop_all()[$name]->bucket;
}

/** @return list<string> the files of the app */
function fop_files(): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/app', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php' && $file->getBasename() !== 'FileStore.php') {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

it('has an answer for copy and deletion for every path a file can lie under', function (): void {
    $ofPeople = array_map(static fn (string $who): string => explode(' by ', $who)[0], array_keys(FILES_OF_PEOPLE));
    $answered = array_unique([...$ofPeople, ...array_keys(FILES_OF_NOBODY)]);
    sort($answered);

    expect($answered)->toBe(array_keys(fop_all()))
        ->and(array_intersect($ofPeople, array_keys(FILES_OF_NOBODY)))->toBe([]);
});

it('has an answer for everybody who stores a file for a person', function (): void {
    $stored = StoredPathScan::of(fop_files());
    $always = fop_always();
    $forPeople = array_filter($stored, static fn (string $whose, string $who): bool => $whose === 'person' || in_array(explode(' by ', $who)[0], $always, true), ARRAY_FILTER_USE_BOTH);

    expect(array_keys($forPeople))->toBe(array_keys(FILES_OF_PEOPLE))
        ->and(array_keys($stored, 'not seen', true))->toBe(STORED_BY_HAND);
});

it('keeps the files that always have a person in the vault', function (): void {
    foreach (fop_always() as $name) {
        expect(fop_bucket($name))->toBe(Bucket::Vault);
    }
});

it('has somebody in the code who names the files of people that lie outside the vault, and nobody else', function (): void {
    $outside = array_filter(FILES_OF_PEOPLE, static fn (string $who): bool => ! in_array(fop_bucket(explode(' by ', $who)[0]), [Bucket::Vault, Bucket::Exports], true), ARRAY_FILTER_USE_KEY);
    $naming = array_column($outside, 'named');

    expect($naming)->toHaveCount(count($outside))->and(array_column(FILES_OF_PEOPLE, 'named'))->toBe($naming);
    $written = array_values(array_filter(fop_files(), static fn (string $file): bool => str_contains((string) file_get_contents($file), 'implements PapersOutsideVault')));
    expect(array_map(static fn (string $file): string => basename($file, '.php'), $written))->toEqualCanonicalizing(array_map(class_basename(...), $naming));
    foreach ($naming as $class) {
        expect(is_a($class, PapersOutsideVault::class, true))->toBeTrue();
    }
});

it('sees a person by name and by place, no person, and a path that goes elsewhere', function (): void {
    $file = (string) tempnam(sys_get_temp_dir(), 'paths');
    file_put_contents($file, <<<'PHP'
        <?php
        class A {
            function byName() { $this->files->storeGenerated(ObjectPath::invoice(), $pdf, 'application/pdf', ownerPersonId: $person->id); }
            function byPlace() { $this->files->store(ObjectPath::brand(), $pdf, 'name', $person->id); }
            function without() { $this->files->storeGenerated(ObjectPath::bankFile(), $pdf, 'a/b', 'name', null, $user->id); $this->files->storePdf(ObjectPath::cmsImage(), $pdf, 5, $user->id); }
            function address() { return ObjectPath::staging($a, $b)->key($id, $now); }
            function elsewhere() { return $this->keep(ObjectPath::cms($id)); }
        }
        PHP);
    $by = ' by '.basename($file, '.php');
    expect(StoredPathScan::of([$file]))->toBe([
        "bankFile{$by}" => 'nobody', "brand{$by}" => 'person', "cms{$by}" => 'not seen', "cmsImage{$by}" => 'nobody', "invoice{$by}" => 'person',
    ]);
    unlink($file);
});
