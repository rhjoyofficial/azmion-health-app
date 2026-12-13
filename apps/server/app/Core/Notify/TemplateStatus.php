<?php

declare(strict_types=1);

namespace App\Core\Notify;

/** spec/02 notification_templates.status. Only a published version is sent; the database freezes published ones. */
enum TemplateStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Retired = 'retired';
}
