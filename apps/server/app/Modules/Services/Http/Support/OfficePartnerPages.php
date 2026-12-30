<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Support;

use App\Core\Areas\AreaTree;
use App\Core\Http\ETag;
use App\Core\Http\ListQuery;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Payments\Support\WaitingShare;
use App\Modules\Services\Actions\Office\SavePartner;
use App\Modules\Services\Actions\Office\SetPartnerStatus;
use App\Modules\Services\Models\Partner;
use App\Modules\Services\Models\PartnerService;
use App\Modules\Services\Models\PartnerUser;
use App\Modules\Services\Support\Labs;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The props of the office pages about partners (types/service-pages.d.ts, AD-47 and AD-48). They name no patient and no order. */
final class OfficePartnerPages
{
    public const string LIST = '/admin/partners';

    /** More people than this do not work at the orders of one partner. */
    private const int MOST_LOGINS = 100;

    public function __construct(
        private readonly AreaTree $areas,
        private readonly WaitingShare $shares,
        private readonly SettingsService $settings,
    ) {}

    /** @return array<string, mixed> OfficePartnersPage */
    public function list(Request $request): array
    {
        $list = ListQuery::from($request)
            ->filters([
                'kind' => 'kind',
                'status' => 'status',
                'q' => static fn (Builder $query, string $word) => $query->whereRaw("name ILIKE ? ESCAPE '\\'", ['%'.addcslashes($word, '%_\\').'%']),
            ])
            ->defaultSort('name');

        return [
            'partners' => $list->cursor(self::counted())->through(fn (Partner $partner): array => $this->row($partner))->toArray(),
            'kinds' => SavePartner::KINDS,
            'createUrl' => self::LIST,
        ];
    }

    /** @return array<string, mixed> OfficePartnerPage */
    public function show(User $viewer, Request $request, string $partnerId): array
    {
        $partner = self::counted()->find($partnerId) ?? throw new NotFoundHttpException;
        $url = self::LIST."/{$partner->id}";
        $lives = $partner->status !== 'ended';
        $isLab = $partner->kind === 'lab';
        $share = $this->shares->of($viewer, $partner->id);

        return [
            'partner' => [
                ...$this->row($partner), 'upazilaId' => $partner->upazila_id, 'areasServed' => $partner->areas_served,
                'phone' => $partner->phone, 'address' => $partner->address, 'version' => ETag::forModel($partner),
            ],
            'places' => ConsentPages::areas(App::getLocale()),
            'prices' => $isLab ? $this->prices($request, $partner, $url, $lives) : null,
            'logins' => $this->logins($partner, $url, $lives),
            'share' => [
                'ownBp' => $partner->commission_bp,
                'forAllBp' => $this->settings->int('services.commission_bp'),
                'isOwnSide' => $share['isOwnSide'],
                'waiting' => $share['waiting'],
            ],
            'actions' => [
                'save' => $lives ? $url : null,
                'pause' => $partner->status === 'active' ? "{$url}/pause" : null,
                'resume' => $partner->status === 'paused' ? "{$url}/resume" : null,
                'end' => $lives ? "{$url}/end" : null,
                'addPrice' => $lives && $isLab ? "{$url}/prices" : null,
                'addLogin' => $lives ? "{$url}/logins" : null,
                'askShare' => $lives && ! $share['isOwnSide'] && $share['waiting'] === null ? "{$url}/share" : null,
            ],
            'listUrl' => self::LIST,
        ];
    }

    /** @return Builder<Partner> */
    private static function counted(): Builder
    {
        return Partner::query()->withCount([
            'orders as open_orders' => static fn (Builder $orders) => $orders->whereIn('status', SetPartnerStatus::OPEN),
            'users as living_logins' => static fn (Builder $logins) => $logins->whereNull('revoked_at'),
        ]);
    }

    /** @return array<string, mixed> OfficePartnerRow */
    private function row(Partner $partner): array
    {
        $place = $partner->upazila_id === null ? null : $this->areas->findUpazila($partner->upazila_id);
        $locale = App::getLocale();

        return [
            'id' => $partner->id, 'name' => $partner->name, 'kind' => $partner->kind, 'status' => $partner->status, 'isSample' => $partner->is_sample,
            'place' => $place === null ? null : $place->upazila->name($locale).', '.$place->district->name($locale),
            'openOrders' => (int) $partner->getAttribute('open_orders'),
            'logins' => (int) $partner->getAttribute('living_logins'),
            'url' => self::LIST."/{$partner->id}",
        ];
    }

    /** @return array<string, mixed> MoreList<PriceLine> */
    private function prices(Request $request, Partner $partner, string $url, bool $lives): array
    {
        return ListQuery::from($request)->defaultSort('code')
            ->cursor(PartnerService::query()->where('partner_id', $partner->id)->where('kind', Labs::TEST))
            ->through(static fn (PartnerService $line): array => [
                'id' => $line->id, 'code' => $line->code, 'nameEn' => $line->name_en, 'nameBn' => $line->name_bn, 'taka' => $line->price_taka,
                'isActive' => $line->is_active, 'saveUrl' => $lives ? "{$url}/prices/{$line->id}" : null,
            ])->toArray();
    }

    /** @return list<array<string, mixed>> PartnerLogin */
    private function logins(Partner $partner, string $url, bool $lives): array
    {
        $rows = PartnerUser::query()->with('user')->where('partner_id', $partner->id)->whereNull('revoked_at')->orderBy('created_at')->orderBy('id')->limit(self::MOST_LOGINS)->get();
        $names = DB::table('staff_profiles')->whereIn('user_id', $rows->pluck('user_id')->all())->pluck('display_name', 'user_id');

        return array_values($rows->map(static fn (PartnerUser $row): array => [
            'name' => $names[$row->user_id] ?? null,
            'phoneMasked' => is_string($row->user?->phone_enc) ? BdPhone::mask($row->user->phone_enc) : null,
            'since' => $row->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'removeUrl' => $lives ? "{$url}/logins/{$row->user_id}/remove" : null,
        ])->all());
    }
}
