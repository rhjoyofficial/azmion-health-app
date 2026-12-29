<?php

declare(strict_types=1);

namespace App\Modules\Admin\Console;

use App\Modules\Admin\Actions\CmsImageCopies;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Run it once after the release that brings the copies or the size (files.width_px, height_px), and after a change of `site.image_widths`: new uploads make their
 * own. It may run again at any time, also beside an upload, a delete or itself.
 */
#[Signature('cms:image-variants {--prune : only remove the copies whose original picture is gone}')]
#[Description('Make the small WebP copies and write the width and height that website pictures still miss (non-zero exit when a picture could not be handled)')]
final class MakeCmsImageVariants extends Command
{
    public function handle(CmsImageCopies $copies): int
    {
        if ($this->option('prune')) {
            $done = $copies->prune();
            $this->info("Copies removed: {$done['removed']}.");
        } else {
            $done = $copies->fill();
            $this->info("Pictures looked at: {$done['pictures']}. Copies made: {$done['made']}. Sizes written: {$done['sized']}.");
        }

        foreach ($done['failed'] as $fileId) {
            $this->error("Could not handle file {$fileId}; the reason is in the log.");
        }

        return $done['failed'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
