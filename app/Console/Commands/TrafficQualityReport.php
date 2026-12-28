<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TrafficQualityReport extends Command
{
    protected $signature = 'traffic:quality {--day= : Baku calendar date YYYY-MM-DD}';

    protected $description = 'Compare click review outcomes with actual CPC charges, by publisher site and placement';

    public function handle(): int
    {
        $date = $this->option('day') ?? now('Asia/Baku')->toDateString();
        if (! is_string($date) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $this->error('Expected YYYY-MM-DD.');

            return self::INVALID;
        }
        $start = Carbon::parse($date, 'Asia/Baku')->startOfDay()->utc();
        $rows = DB::table('click_reviews as r')
            ->join('clicks as c', 'c.id', '=', 'r.click_id')
            ->leftJoin('ad_units as u', 'u.id', '=', 'c.ad_unit_id')
            ->leftJoin('sites as s', 's.id', '=', 'u.site_id')
            ->leftJoin('ad_charges as a', 'a.delivery_id', '=', 'r.delivery_id')
            ->where('r.created_at', '>=', $start)->where('r.created_at', '<', $start->copy()->addDay())
            ->select('s.host', 'c.ad_unit_id', 'r.mode', 'r.status', 'r.reason')
            ->selectRaw('count(*) as clicks, count(a.id) as billed, coalesce(sum(a.cost),0) as cost')
            ->groupBy('s.host', 'c.ad_unit_id', 'r.mode', 'r.status', 'r.reason')
            ->orderBy('s.host')->orderBy('c.ad_unit_id')->orderBy('r.status')->get();

        $this->info("CPC reviews for $date (Asia/Baku). Shadow decisions do not change billing.");
        $this->table(['Site', 'Unit', 'Mode', 'Decision', 'Reason', 'Clicks', 'Billed', 'AZN'],
            $rows->map(fn ($row) => array_values((array) $row))->all());

        return self::SUCCESS;
    }
}
