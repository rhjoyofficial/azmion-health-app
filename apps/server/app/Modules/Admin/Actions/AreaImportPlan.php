<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions;

/**
 * What an areas import adds and which names differ (plan-WP-09 decision 23): the answer of a preview, and of an apply
 * after it wrote the added rows.
 */
final readonly class AreaImportPlan
{
    /**
     * @param  list<array{code: string, parent_code: string, level: string, name_en: string, name_bn: string}>  $added
     * @param  list<array{code: string, name_en: string, name_bn: string}>  $differences  names in the file that differ from the table
     */
    public function __construct(
        public array $added,
        public array $differences,
    ) {}
}
