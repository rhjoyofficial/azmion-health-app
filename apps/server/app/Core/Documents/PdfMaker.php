<?php

declare(strict_types=1);

namespace App\Core\Documents;

/** Makes one of our own pages into a PDF (plan-WP-13 decision 36). It knows nothing about what stands on the page. */
interface PdfMaker
{
    /**
     * The whole PDF, checked: it has the pages that were expected. Slow (a second or more): never inside a transaction.
     *
     * @throws PdfNotMade nothing was made; the caller keeps its paper without a file and tries again later
     */
    public function make(PrintPage $page): string;
}
