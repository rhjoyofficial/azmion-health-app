<?php

declare(strict_types=1);

namespace App\Core\Ui;

use App\Core\Audit\AuditTrailReader;
use App\Core\Http\Paginated;
use App\Core\Http\PublicUrl;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The record history page of the admin panel (plan-WP-09 decision 48): `admin/history` with the record named, its
 * trail (AuditTrailReader, cursor mode, newest first) and a Back link to the record. Each module's route decides who
 * may see a trail (the read right of the record, with `can:`) and finds the record; this only builds the props, the
 * same for every record type (resources/js/types/admin-pages.d.ts RecordHistoryPageProps). There is no route that
 * shows the trail of any subject.
 *
 * @phpstan-import-type AuditTrailEntry from AuditTrailReader
 */
final class RecordHistoryPage
{
    /**
     * @param  'role'|'staff'|'rule_set'|'area'|'cms_entry'|'data_request'|'account'|'video'  $type
     * @param  Paginated<AuditTrailEntry>  $trail
     */
    public static function render(string $type, string $label, Paginated $trail, string $backPath): Response
    {
        return Inertia::render('admin/history', [
            'subject' => ['type' => $type, 'label' => $label],
            'history' => $trail->toArray(),
            'actions' => ['back' => PublicUrl::to($backPath)],
        ]);
    }
}
