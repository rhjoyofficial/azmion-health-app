<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

/** How a member stands to the holder (plan-WP-08 decision 13); the CHECKs of family_members and account_invitations hold it too. */
enum Relationship: string
{
    case Son = 'son';
    case Daughter = 'daughter';
    case Father = 'father';
    case Mother = 'mother';
    case Grandparent = 'grandparent';
    case Grandchild = 'grandchild';
    case Spouse = 'spouse';
    case Sibling = 'sibling';
    case Other = 'other';
}
