<?php

declare(strict_types=1);

namespace App\Core\Ui;

use Inertia\RenderContext;
use Inertia\Support\Header;

/** Whether an open page asks for some of its props again, and for which: a shared number costs a question only when the page wants it. */
final class AskedAgain
{
    /** Null: the whole page is drawn. Else whether the page names this prop; then it needs an answer also when there is nothing, or the old one stays. */
    public static function names(RenderContext $context, string $prop): ?bool
    {
        $asked = $context->request->header(Header::PARTIAL_COMPONENT) === $context->component
            ? array_filter(explode(',', (string) $context->request->header(Header::PARTIAL_ONLY))) : [];

        return $asked === [] ? null : in_array($prop, $asked, true);
    }
}
