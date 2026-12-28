<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Notices;

use App\Core\Notify\Models\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Where a notice leads, made from the type of its thing for the website the reader is on (plan-WP-15 decision 16). The row holds a
 * type and an id only; an address never comes from it. The page behind the address asks for the right again.
 *
 * A package whose notices have a link adds its type here. Null: this website has no page for it.
 */
final class NoticeAddresses
{
    /** type => surface => route, with the parameters `id`, `person` (of the notice) or `doctor` (of the offer) */
    private const array ROUTES = [
        'booking' => [
            'app' => ['app.people.bookings.show', ['person' => 'person', 'booking' => 'id']],
            'console' => ['console.bookings.show', ['booking' => 'id']],
            'admin' => ['admin.bookings.show', ['booking' => 'id']],
        ],
        'family_member' => ['app' => ['app.family', []]],
        'caregiver_link' => ['app' => ['app.caregivers', []]],
        'vault_shares' => [
            'app' => ['app.people.vault.shares.index', ['person' => 'id']],
            'console' => ['console.shared-records.person', ['person' => 'id']],
        ],
        'phone_move' => ['admin' => ['admin.phone-moves.show', ['move' => 'id']]],
        'doctor_document_type' => ['console' => ['console.credentials', []]],
        'doctor_fee_offer' => [
            'console' => ['console.fee-offers', []],
            'admin' => ['admin.doctors.show', ['doctor' => 'doctor']],
        ],
        'health_video' => [
            'console' => ['console.videos.show', ['video' => 'id']],
            'admin' => ['admin.videos.show', ['video' => 'id']],
        ],
        'doctor_application' => ['admin' => ['admin.doctor-applications.show', ['doctor' => 'id']]],
        'doctor' => ['admin' => ['admin.doctors.show', ['doctor' => 'id']]],
        // WP-13a brings the pages of the money.
        'checkout' => [],
        'patient_due' => [],
    ];

    public static function knows(string $type): bool
    {
        return array_key_exists($type, self::ROUTES);
    }

    /**
     * @param  'app'|'console'|'admin'  $surface
     * @param  list<Notification>  $notices  those that can be opened
     * @return array<string, string> id of the notice => the address on this website
     */
    public function of(string $surface, array $notices): array
    {
        $offers = $surface === 'admin' ? array_filter($notices, fn (Notification $one): bool => ($one->data['type'] ?? null) === 'doctor_fee_offer') : [];
        $doctors = $offers === [] ? [] : DB::table('doctor_fee_offers')->whereIn('id', array_map(fn (Notification $one): ?string => $one->data['id'] ?? null, $offers))->pluck('doctor_id', 'id')->all();

        $addresses = [];
        foreach ($notices as $notice) {
            [$route, $names] = self::ROUTES[$notice->data['type'] ?? ''][$surface] ?? [null, []];
            $known = ['id' => $notice->data['id'] ?? null, 'person' => $notice->person_id, 'doctor' => $doctors[$notice->data['id'] ?? ''] ?? null];
            $values = array_map(fn (string $name): ?string => $known[$name], $names);
            if ($route !== null && ! in_array(null, $values, true)) {
                $addresses[$notice->id] = route($route, $values, false);
            }
        }

        return $addresses;
    }
}
