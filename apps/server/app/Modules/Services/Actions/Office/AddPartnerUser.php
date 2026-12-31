<?php

declare(strict_types=1);

namespace App\Modules\Services\Actions\Office;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Foundation\Actions\GrantRole;
use App\Modules\Foundation\Actions\OpenPartnerLogin;
use App\Modules\Foundation\Support\AccessProblem;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Support\PartnerBook;
use App\Modules\Services\Support\ServicePermissions;
use App\Modules\Services\Support\ServiceProblem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** A login for somebody at a partner, made by the office (plan-WP-22 decision 13). One login works for one partner at a time. */
final class AddPartnerUser
{
    public function __construct(private readonly PartnerBook $partners, private readonly OpenPartnerLogin $open, private readonly GrantRole $grant, private readonly AuditLogger $audit) {}

    /**
     * @throws AccessProblem phone_invalid (422), own_number, partner_login_closed (409)
     * @throws ServiceProblem partner_ended, works_already (409)
     */
    public function handle(User $by, string $partnerId, #[SensitiveParameter] string $phone, string $name, string $reason): PartnerUser
    {
        try {
            return DB::transaction(function () use ($by, $partnerId, $phone, $name, $reason): PartnerUser {
                $partner = $this->partners->lockLiving($partnerId);
                $login = $this->open->handle($by, ServicePermissions::PARTNERS, $phone, $name, $reason);
                if (PartnerUser::query()->where('user_id', $login->id)->whereNull('revoked_at')->exists()) {
                    throw new ServiceProblem('works_already', field: 'phone');
                }
                $row = PartnerUser::query()->create(['partner_id' => $partner->id, 'user_id' => $login->id, 'role' => 'staff']);
                // At the commit the database wants both or neither.
                $this->grant->handle($login, 'PU', $by, 'partner', $partner->id);
                $this->audit->audit('partner_user.added', $row, after: ['partner_id' => $partner->id, 'user_id' => $login->id], reason: $reason);

                return $row;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Two partners took the same login at the same moment.
            throw str_contains($e->getMessage(), 'partner_users_one_place_unique') ? new ServiceProblem('works_already', field: 'phone') : $e;
        }
    }
}
