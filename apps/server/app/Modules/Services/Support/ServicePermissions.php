<?php

declare(strict_types=1);

namespace App\Modules\Services\Support;

/** The keys of the permission matrix that the routes of this module ask for. */
final class ServicePermissions
{
    public const string PLACE = 'services.orders.place';

    public const string PARTNER_ORDERS = 'services.partner_orders.manage';

    public const string PARTNERS = 'services.partners.manage';

    /** WP-22b: medicines of a signed prescription go to a pharmacy. */
    public const string SEND_PAPER = 'prescriptions.prescriptions.send_to_pharmacy';

    /** All orders for the office; finance holds it too and sees only the money (OfficeOrderPages). */
    public const string TRACK = 'services.orders.track';
}
