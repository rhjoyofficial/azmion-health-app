<?php

declare(strict_types=1);

namespace App\Core\Reports;

/**
 * What one number means, written once (plan-WP-24 decision 1): the tile, the report and the nightly count ask the same class, so two pages
 * cannot disagree. Its name and the sentence that explains it are the words `staff_home.number.<key>.name` and `.what`.
 */
interface Number
{
    public const string TAG = 'core.reports.number';

    /** Its name in `daily_metrics.metric`; it never changes, or the past is lost. */
    public function key(): string;

    public function unit(): Unit;

    /** False: the night writes nothing of it down, because it speaks only of now (what is still to come) or only a report asks for it. */
    public function isKept(): bool;

    /**
     * @param  list<Part>  $by  without one there is always exactly one answer, 0 when there is nothing
     * @param  array<string, string>  $only  Part value => which one
     * @return list<Slice> in the order of the parts
     */
    public function of(Span $span, array $by = [], array $only = []): array;
}
