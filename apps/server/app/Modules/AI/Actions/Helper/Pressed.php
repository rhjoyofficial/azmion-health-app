<?php

declare(strict_types=1);

namespace App\Modules\AI\Actions\Helper;

/** A button of the page instead of words: a topic by its code, or an own medicine by the id of its line on the prescription. */
final readonly class Pressed
{
    public function __construct(public ?string $topic = null, public ?string $medicine = null) {}
}
