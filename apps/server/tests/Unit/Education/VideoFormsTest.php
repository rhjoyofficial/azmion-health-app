<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
 * A refused form of the videos keeps nothing of what was typed (VideoRequest). That holds only while every form of the module is one:
 * a FormRequest beside it, or a check inside a controller, would put a title or a note into the session.
 */

it('has no form beside VideoRequest, and checks no fields in a controller', function (): void {
    $found = [];
    $files = Finder::create()->files()->in(dirname(__DIR__, 3).'/app/Modules/Education')->name('*.php');
    foreach ($files as $file) {
        if ($file->getFilename() !== 'VideoRequest.php' && preg_match('/extends FormRequest|->validate(WithBag)?\(|Validator::|withInput\(/', $file->getContents()) === 1) {
            $found[] = $file->getRelativePathname();
        }
    }

    expect(count($files))->toBeGreaterThan(50)->and($found)->toBe([]);
});
