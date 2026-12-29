<?php

declare(strict_types=1);

use Tests\Architecture\Support\SourceScan;

/*
 * plan-WP-08 decision 3, plan-WP-18 "Step 0: for the lead" point 1: who may see what is asked of PersonAccess, and the shares
 * with doctors go through Support\DoctorShares. A query of the grants anywhere else would repeat the conditions and forget one.
 */

test('no code outside Accounts names the table access_grants', function (): void {
    expect(SourceScan::tableMentions(SourceScan::appFiles(skipDirs: ['Modules/Accounts']), ['access_grants']))->toBe([])
        ->and(SourceScan::tableMentions(SourceScan::appFiles(), ['access_grants']))->not->toBe([]);
});
