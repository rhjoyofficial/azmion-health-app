<?php

declare(strict_types=1);

namespace Database\Seeders\Admin;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Areas for the test build (plan-WP-05 decision 21, open question 1 default): Bangladesh > Barishal > Barguna > its
 * 6 upazilas, upazilas in coverage. Reference data: `db:seed` in any environment, upserted by code.
 *
 * Codes are BBS geocodes (division 2 digits, district 4, upazila 6). Checked at build (13 Dec 2026) against the
 * Bangladesh Core FHIR guide (fhir.dghs.gov.bd: division 10, district 1004; the paurashava codes 1004000920 Amtali and
 * 1004002840 Barguna carry upazila 09 and 28) and GeoNames (100447 Betagi, 100485 Patharghata). Bamna (19) and
 * Taltali (90) could not be checked, so they carry the SAMPLE- prefix (ASSUMPTION) until ops imports the full BBS list.
 */
final class AreaSeeder extends Seeder
{
    /** code => [level, parent code, English, Bangla, sort] in parent-first order */
    public const array AREAS = [
        'BD' => ['country', null, 'Bangladesh', 'বাংলাদেশ', 1],
        '10' => ['division', 'BD', 'Barishal', 'বরিশাল', 1],
        '1004' => ['district', '10', 'Barguna', 'বরগুনা', 1],
        '100409' => ['upazila', '1004', 'Amtali', 'আমতলী', 1],
        'SAMPLE-100419' => ['upazila', '1004', 'Bamna', 'বামনা', 2],
        '100428' => ['upazila', '1004', 'Barguna Sadar', 'বরগুনা সদর', 3],
        '100447' => ['upazila', '1004', 'Betagi', 'বেতাগী', 4],
        '100485' => ['upazila', '1004', 'Patharghata', 'পাথরঘাটা', 5],
        'SAMPLE-100490' => ['upazila', '1004', 'Taltali', 'তালতলী', 6],
    ];

    public function run(): void
    {
        foreach (self::AREAS as $code => [$level, $parentCode, $nameEn, $nameBn, $sort]) {
            $parentId = $parentCode === null ? null : DB::table('areas')->where('code', $parentCode)->value('id');

            // level, parent and code never change (areas guard); only the names, coverage and order are refreshed.
            DB::table('areas')->upsert(
                [[
                    'code' => $code, 'level' => $level, 'parent_id' => $parentId, 'name_en' => $nameEn, 'name_bn' => $nameBn,
                    'in_coverage' => $level === 'upazila', 'sort' => $sort,
                ]],
                ['code'],
                ['name_en', 'name_bn', 'in_coverage', 'sort'],
            );
        }
    }
}
