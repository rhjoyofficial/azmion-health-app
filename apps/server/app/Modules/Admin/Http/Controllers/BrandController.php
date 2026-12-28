<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingScope;
use App\Core\Settings\SettingsService;
use App\Core\Settings\WarningText;
use App\Core\Ui\BrandTheme;
use App\Core\Ui\BrandTokens;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Admin\Actions\SaveBrand;
use App\Modules\Admin\Actions\UploadBrandLogo;
use App\Modules\Admin\Http\Requests\Brand\BrandPreviewRequest;
use App\Modules\Admin\Http\Requests\Brand\SaveBrandRequest;
use App\Modules\Admin\Http\Requests\Brand\UploadBrandLogoRequest;
use App\Modules\Admin\Support\BrandHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * AD-38 brand (plan-WP-09 decisions 25 to 27, 56): the page, its history, the colour preview (JSON, saves nothing),
 * the logo upload (JSON 201 { fileId, url }) and the save (303 back with a toast). Who: `admin.brand.set` (ADM) on
 * every route; the upload and the save also need a fresh step-up (route middleware, and set() checks it again).
 * Props: `BrandPageProps` and `BrandHistoryPageProps` (types/admin-pages.d.ts).
 */
final class BrandController
{
    public function __construct(private readonly SettingsService $settings) {}

    public function show(): Response
    {
        $tokens = BrandTokens::fromSetting($this->settings->get('brand.colour_tokens'))->values();
        $logo = $this->settings->get('brand.logo_file');
        $logoUrl = BrandTheme::logoUrl($logo);
        $nameBn = $this->settings->get('brand.name_bn');

        return Inertia::render('admin/brand/index', [
            'values' => [
                'nameEn' => (string) $this->settings->get('brand.name_en'),
                'nameBn' => is_string($nameBn) ? $nameBn : '',
                'logo' => $logoUrl === null || ! is_string($logo) ? null : ['fileId' => strtolower($logo), 'url' => $logoUrl],
                'colourTokens' => $tokens,
                'supportPhone' => (string) $this->settings->get('brand.support_phone'),
            ],
            'brandVersion' => $this->settings->brandVersion(),
            'tokenNames' => array_keys(BrandTokens::DESIGN),
            'contrast' => BrandTokens::fromSetting($tokens)->contrast(),
            'write' => ['stepUp' => true],
            'actions' => [
                'preview' => PublicUrl::to('/admin/brand/preview'),
                'uploadLogo' => PublicUrl::to('/admin/brand/logo'),
                'save' => PublicUrl::to('/admin/brand'),
                'history' => PublicUrl::to('/admin/brand/history'),
            ],
        ]);
    }

    public function history(Request $request, BrandHistory $history): Response
    {
        return Inertia::render('admin/brand/history', [
            'history' => $history->page($request),
            'actions' => ['back' => PublicUrl::to('/admin/brand'), 'useAgain' => PublicUrl::to('/admin/brand')],
        ]);
    }

    /** The CSS variables and every pair as typed (not the safe fallback), so the admin sees what would fail. */
    public function preview(BrandPreviewRequest $request): JsonResponse
    {
        $tokens = BrandTokens::fromSetting($request->colourTokens());

        // What the typed names cost in SMS (plan-WP-15 decision 5). It warns, it never refuses.
        $warnings = [];
        foreach (['brand.name_en' => 'nameEn', 'brand.name_bn' => 'nameBn'] as $key => $field) {
            array_push($warnings, ...$this->settings->warnings($key, trim((string) $request->validated($field)), SettingScope::global()));
        }

        return new JsonResponse([
            'cssVars' => $tokens->cssVariables(), 'contrast' => $tokens->contrast(),
            'warnings' => array_map(fn (WarningText $warning): string => $warning->text(), $warnings),
        ]);
    }

    public function uploadLogo(UploadBrandLogoRequest $request, UploadBrandLogo $upload): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        ['file' => $file, 'bytes' => $bytes] = $upload->handle($request->bytes(), (string) $user->id);

        // A data link: the file is not public until a brand save names it (decision 28), so the page shows these bytes.
        return new JsonResponse(['fileId' => $file->id, 'url' => 'data:image/png;base64,'.base64_encode($bytes)], 201);
    }

    public function update(SaveBrandRequest $request, SaveBrand $save): RedirectResponse
    {
        $written = $save->handle($request->values(), $request->brandVersion(), $request->reason());
        Inertia::flash('toast', $written > 0
            ? ['type' => 'success', 'message' => Words::get('admin_brand.toast.saved')]
            : ['type' => 'info', 'message' => Words::get('admin_brand.toast.unchanged')]);

        return back(303);
    }
}
