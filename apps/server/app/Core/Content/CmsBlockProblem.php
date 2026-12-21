<?php

declare(strict_types=1);

namespace App\Core\Content;

use Illuminate\Contracts\Debug\ShouldntReport;
use InvalidArgumentException;

/**
 * Website content that CmsBlocks refuses (plan-WP-09 decision 39). `path` names the field inside the block list in dot
 * form ("3.spans.0.href"; empty for the list as a whole), `reason` is one stable word the caller turns into the words
 * of a form error: not_list, too_many_blocks, too_large, bad_value, unknown_type, unknown_key, required, too_long,
 * control_character, bad_href, image_not_live. The message never repeats what was typed.
 */
final class CmsBlockProblem extends InvalidArgumentException implements ShouldntReport
{
    public const array REASONS = [
        'not_list', 'too_many_blocks', 'too_large', 'bad_value', 'unknown_type', 'unknown_key', 'required', 'too_long',
        'control_character', 'bad_href', 'image_not_live',
    ];

    public function __construct(public readonly string $path, public readonly string $reason)
    {
        parent::__construct("cms block refused at '{$path}': {$reason}");
    }
}
