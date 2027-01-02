<?php

declare(strict_types=1);

namespace Tests\Fixtures\Architecture;

use Illuminate\Support\Facades\DB;

/**
 * Planted code for the rule "a piece of a list has a firm order" (tests/Architecture/ListOrderTest.php). Never run, only read as text.
 * The scan must name every line marked LOOSE and none of those marked FIRM.
 */
final class ListOrders
{
    private const int ROWS = 50;

    public function lists(object $rows, int $page, string $order): void
    {
        DB::table('dues')->orderBy('created_at')->limit(self::ROWS)->get(); // LOOSE
        DB::table('dues')->latest()->paginate(20); // LOOSE
        DB::table('dues')->orderByDesc('created_at')->orderBy('id')->limit(self::ROWS)->get(); // LOOSE
        DB::table('dues')->orderBy('created_at', 'desc')->orderBy('dues.id')->offset($page)->limit(20)->get(); // LOOSE
        DB::table('dues')->orderBy('id')->reorder('created_at')->limit(20)->get(); // LOOSE
        DB::table('dues')->orderByRaw('min(since), word')->forPage($page, 20)->get(); // LOOSE
        DB::table('dues')->orderBy('created_at')->orderBy($order)->limit(20)->get(); // LOOSE
        DB::table('dues')->where('status', 'open')->limit(20)->get(); // LOOSE
        $rows->where('status', 'open')->limit(20)->pluck('id'); // LOOSE
        $rows->where('status', DB::table('dues')->orderBy('valid')->limit(20)->get())->first(); // LOOSE
        DB::select('SELECT * FROM dues ORDER BY created_at DESC LIMIT ?', [20]); // LOOSE
        DB::select('SELECT * FROM dues WHERE id > ? LIMIT 20', [$page]); // LOOSE
        DB::select("SELECT * FROM dues ORDER BY {$order} LIMIT 20"); // LOOSE
        DB::select('SELECT * FROM (SELECT * FROM dues ORDER BY created_at, id LIMIT 20) d ORDER BY id DESC, created_at OFFSET ? LIMIT ?', [$page, 20]); // LOOSE

        DB::table('dues')->orderBy('created_at')->orderBy('id')->limit(self::ROWS)->get(); // FIRM
        DB::table('dues')->latest()->orderByDesc('dues.id')->paginate(20); // FIRM
        DB::table('dues')->orderBy('created_at', 'desc')->orderBy('id', 'DESC')->offset($page)->limit(20)->get(); // FIRM
        DB::table('dues')->orderByRaw('min(since), person_id')->forPage($page, 20)->get(); // FIRM
        DB::table('dues')->orderByRaw('coalesce(a, b) DESC NULLS LAST, id DESC')->limit(20)->get(); // FIRM
        DB::table('dues')->orderBy('created_at')->limit(1)->get(); // FIRM
        DB::table('dues')->orderBy('created_at')->get()->take(20); // FIRM
        DB::table('dues')->orderBy('created_at')->first(); // FIRM
        $rows->take(20)->values(); // FIRM
        $rows->limit($order); // FIRM
        $this->forPage()->get(); // FIRM
        DB::select('SELECT * FROM dues ORDER BY created_at DESC, id DESC LIMIT ?', [20]); // FIRM
        DB::select('SELECT * FROM dues ORDER BY created_at LIMIT 1'); // FIRM
        // DB::table('dues')->orderBy('created_at')->limit(20)->get();
    }
}
