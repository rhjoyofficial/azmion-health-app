<?php

declare(strict_types=1);

namespace App\Core\Audit;

/** Why a reader may see a sensitive record: the access_logs.basis CHECK list of spec/02. */
enum AccessBasis: string
{
    case Own = 'own';
    case ActingFor = 'acting_for';
    case Consult = 'consult';
    case Share = 'share';
    case Emergency = 'emergency';
    case PartnerOrder = 'partner_order';
    case StaffPermission = 'staff_permission';
}
