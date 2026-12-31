<?php

declare(strict_types=1);

namespace App\Modules\Services\DataRights;

use App\Core\DataRights\ExportBundle;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Support\Sections\SectionPart;
use App\Modules\Services\Models\ServiceOrder;
use App\Modules\Services\Models\ServiceOrderItem;
use Carbon\CarbonImmutable;

/**
 * The orders of one person in the copy of their data, the newest first: what they ordered, where, for how much and how it ended. The visitor
 * is somebody else and stands in no copy; what was paid and what went back stands with the money, the report with the health record.
 */
final class OrdersCopy
{
    /** Our states in the words of FHIR; our own word stands in the lines. */
    private const array FHIR = ['completed' => 'completed', 'cancelled' => 'revoked', 'rejected' => 'revoked'];

    public function write(string $key, string $personId, ExportBundle $bundle): void
    {
        $part = new SectionPart;
        $orders = ServiceOrder::query()->where('person_id', $personId)->with(['partner', 'items'])->orderByDesc('created_at')->orderByDesc('id')->get();
        foreach ($orders as $order) {
            $part->line('service_order', $order->number, SectionPart::day($order->created_at), SectionPart::word("service_kind.{$order->kind}"), $order->partner?->name,
                SectionPart::word("service_status.{$order->status}"), $order->priced_at === null ? null : self::taka($order->total_taka));
            foreach ($order->items as $line) {
                // A pharmacy counts tablets, and what it did not have or has not priced yet has no price.
                $part->line('service_line', $line->name_snapshot.' x '.($line->pieces ?? $line->quantity),
                    match (true) {
                        $line->is_available === false => SectionPart::word('service_missing'),
                        $order->priced_at === null => null,
                        default => self::taka($line->line_total_taka),
                    });
            }
            if ($order->wanted_from !== null) {
                $part->line('service_visit', self::time($order->wanted_from));
            }
            $part->line('service_address', $order->address_enc);
            $part->resource(self::request($order));
        }

        $bundle->put($key, $part->toArray());
    }

    /** @return array<string, mixed> */
    private static function request(ServiceOrder $order): array
    {
        return [
            'resourceType' => 'ServiceRequest',
            'id' => $order->id,
            'identifier' => [['system' => 'urn:dorodi:order', 'value' => $order->number]],
            'status' => self::FHIR[$order->status] ?? 'active',
            'intent' => 'order',
            'code' => ['text' => $order->items->map(static fn (ServiceOrderItem $line): string => $line->name_snapshot)->implode(', ')],
            'subject' => ['reference' => "Patient/{$order->person_id}"],
            'authoredOn' => SectionPart::moment($order->created_at),
            'performer' => [['display' => $order->partner?->name]],
        ];
    }

    private static function time(CarbonImmutable $at): string
    {
        return DhakaTime::toDhaka($at)->format('Y-m-d H:i');
    }

    private static function taka(int $taka): string
    {
        return '৳'.$taka;
    }
}
