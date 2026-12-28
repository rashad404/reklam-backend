<?php

namespace App\Services;

use App\Models\Ad;
use App\Models\AdUnit;
use App\Models\Advertiser;
use App\Models\Campaign;
use App\Models\Publisher;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

final class Delivery
{
    public static function signal(AdUnit $unit, int $ad, string $metric): void
    {
        $key = ['day' => now('Asia/Baku')->toDateString(), 'ad_unit_id' => $unit->id, 'ad_id' => $ad];
        DB::table('slot_activity')->insertOrIgnore($key);
        DB::table('slot_activity')->where($key)->increment($metric, 1, $metric === 'renders' ? ['last_render' => now()] : []);
    }

    public static function fits(Campaign $campaign, AdUnit $unit, string $device): bool
    {
        $rules = $campaign->targeting_json ?? [];
        $time = now('Asia/Baku');
        $host = $unit->servingHost();

        if (! is_array($rules)) {
            return false;
        }
        foreach (['devices', 'days', 'include', 'exclude'] as $list) {
            if (array_key_exists($list, $rules) && ! is_array($rules[$list])) {
                return false;
            }
        }

        return (! isset($rules['category']) || $unit->site?->category === $rules['category'])
          && (! isset($rules['language']) || $unit->site?->language === $rules['language'])
          && ! array_diff(array_keys($rules), ['category', 'language', 'include', 'exclude', 'devices', 'days', 'start_hour', 'end_hour'])
          && (! array_key_exists('include', $rules) || in_array($host, $rules['include'], true))
          && ! in_array($host, $rules['exclude'] ?? [], true)
          && (empty($rules['devices']) || in_array($device, $rules['devices'], true))
          && (empty($rules['days']) || in_array($time->dayOfWeekIso, $rules['days'], true))
          && $time->hour >= ($rules['start_hour'] ?? 0) && $time->hour < ($rules['end_hour'] ?? 24);
    }

    // Bids have four decimal places. Keep all pricing math in billionths of AZN.
    public static function units($amount): int
    {
        return BigDecimal::of((string) ($amount ?? 0))->withPointMovedRight(9)->toInt();
    }

    private static function amount(int $units): string
    {
        return (string) BigDecimal::ofUnscaledValue($units, 9);
    }

    public static function price(Campaign $c): int
    {
        return $c->cpc_bid ? self::units($c->cpc_bid) : intdiv(self::units($c->cpm_bid), 1000);
    }

    public static function funded(Campaign $c, Advertiser $a): bool
    {
        $price = self::price($c);
        if ($price <= 0 || self::units($a->balance) < $price || self::units($c->spent) + $price > self::units($c->budget)) {
            return false;
        }
        if (! $c->daily_budget) {
            return true;
        }
        $daily = DB::table('ad_charges')->where('campaign_id', $c->id)->where('created_at', '>=', now('Asia/Baku')->startOfDay()->utc())->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->sum('cost');

        return self::units(number_format((float) $daily, 9, '.', '')) + $price <= self::units($c->daily_budget);
    }

    public static function charge(array $delivery, Ad $ad, AdUnit $unit, string $kind): void
    {
        DB::transaction(function () use ($delivery, $ad, $unit, $kind) {
            $c = Campaign::lockForUpdate()->find($ad->campaign_id);
            if (! $c || $c->status !== 'active' || ($kind === 'click') !== boolval($c->cpc_bid)) {
                return;
            }
            $a = Advertiser::lockForUpdate()->find($c->advertiser_id);
            $p = Publisher::lockForUpdate()->find($unit->publisher_id);
            if (! $a || ! $p || $a->status !== 'active' || $p->status !== 'approved' || ! self::funded($c, $a)) {
                return;
            }
            $price = self::price($c);
            if (($delivery['price'] ?? null) !== $price || ($delivery['kind'] ?? null) !== $kind) {
                return;
            }
            $cost = self::amount($price);
            $net = self::amount((int) round($price * (1 - $p->platformCommissionRate())));
            if (DB::table('ad_charges')->where('delivery_id', $delivery['id'])->exists()) {
                return;
            }
            DB::table('ad_charges')->insert(['delivery_id' => $delivery['id'], 'kind' => $kind, 'ad_id' => $ad->id, 'campaign_id' => $c->id, 'advertiser_id' => $a->id, 'publisher_id' => $p->id, 'ad_unit_id' => $unit->id, 'cost' => $cost, 'net' => $net, 'created_at' => now()]);
            $c->update(['spent' => self::amount(self::units($c->spent) + $price)]);
            $a->update(['balance' => self::amount(self::units($a->balance) - $price), 'total_spent' => self::amount(self::units($a->total_spent) + $price)]);
            $p->update(['balance' => self::amount(self::units($p->balance) + self::units($net)), 'total_earned' => self::amount(self::units($p->total_earned) + self::units($net))]);
        }, 3);
    }
}
