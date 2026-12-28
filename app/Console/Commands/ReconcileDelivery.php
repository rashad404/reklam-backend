<?php

namespace App\Console\Commands;

use Brick\Math\BigDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileDelivery extends Command
{
    protected $signature = 'delivery:reconcile';

    protected $description = 'Compare existing balances with opening amounts and delivery entries without changing data';

    public function handle(): int
    {
        return DB::transaction(function () {
            $mismatches = 0;
            foreach (['advertisers' => ['advertiser_id', 'balance', 'cost', -1], 'publishers' => ['publisher_id', 'balance', 'net', 1], 'campaigns' => ['campaign_id', 'spent', 'cost', 1]] as $table => [$key,$field,$amount,$sign]) {
                $charges = DB::table('ad_charges')->selectRaw("$key as owner, sum($amount) as movement")->groupBy($key);
                $records = DB::table("$table as t")->leftJoin('account_openings as o', fn ($j) => $j->on('t.id', '=', 'o.entity_id')->where('o.entity', $table))
                    ->leftJoinSub($charges, 'c', 'c.owner', '=', 't.id')->select(['t.id', "t.$field as actual", 'o.amount', 'c.movement']);
                foreach ($records->cursor() as $record) {
                    $expected = BigDecimal::of((string) ($record->amount ?? 0))->plus(BigDecimal::of((string) ($record->movement ?? 0))->multipliedBy($sign));
                    if (! $expected->isEqualTo((string) ($record->actual ?? 0))) {
                        $this->warn("Check $table #$record->id for adjustments outside delivery");
                        $mismatches++;
                    }
                }
            }
            $this->line("Unexplained balances: $mismatches");

            return $mismatches ? self::FAILURE : self::SUCCESS;
        });
    }
}
