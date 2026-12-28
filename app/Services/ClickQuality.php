<?php

namespace App\Services;

use App\Models\Ad;
use App\Models\AdUnit;
use App\Models\Click;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class ClickQuality
{
    // Only compare the two requests for one delivery. Never persist a browser identifier.
    public static function browser(Request $request, string $id): string
    {
        return substr(hash('sha256', $id.'|'.$request->userAgent()), 0, 24);
    }

    public static function record(Click $click, array $delivery, Request $request, Ad $ad, AdUnit $unit): void
    {
        $mode = config('reklam.click_quality');
        if (! in_array($mode, ['shadow', 'enforce'], true)) {
            // A configuration error must never enable settlement.
            $mode = 'hold';
        }
        DB::table('click_reviews')->insert([
            'delivery_id' => $delivery['id'],
            'click_id' => $click->id,
            'publisher_id' => $unit->publisher_id,
            'page_id' => $delivery['page'] ?? null,
            'price' => $delivery['price'],
            'mode' => $mode,
            'same_browser' => ($delivery['browser'] ?? null) === self::browser($request, $delivery['id']),
            'created_at' => now(),
        ]);

        if ($mode === 'shadow' && $click->is_unique) {
            Delivery::charge($delivery, $ad, $unit, 'click');
        }
    }

    public static function review(int $id): void
    {
        DB::transaction(function () use ($id) {
            $review = DB::table('click_reviews')->where('id', $id)->where('status', 'pending')
                ->where('created_at', '<=', now()->subSeconds(90))->lockForUpdate()->first();
            if (! $review) {
                return;
            }
            $click = Click::findOrFail($review->click_id);
            $events = DB::table('delivery_events')->where('delivery_id', $review->delivery_id)->pluck('kind');
            $rendered = $events->contains('impression');
            $activated = $events->contains('activation');
            $viewed = $events->contains('viewable');
            $time = Carbon::parse($review->created_at, 'UTC');

            [$status, $reason] = match (true) {
                ! $click->is_unique => ['invalid', 'duplicate'],
                ! $rendered && ! $activated => ['invalid', 'no_render_or_activation'],
                self::burst($review, $time) => ['suspicious', 'page_burst'],
                ! $rendered => ['suspicious', 'missing_render'],
                ! $activated => ['suspicious', 'missing_activation'],
                ! $review->same_browser => ['suspicious', 'browser_changed'],
                default => ['valid', 'matched'],
            };

            // Mode is fixed at click time. Never settle a shadow click twice.
            if ($status === 'valid' && $review->mode === 'enforce') {
                self::settle($click, $review, $time);
            }
            $billed = DB::table('ad_charges')->where('delivery_id', $review->delivery_id)->exists();
            DB::table('click_reviews')->where('id', $id)->update(
                compact('status', 'reason', 'rendered', 'activated', 'viewed', 'billed') + ['reviewed_at' => now()]
            );
        }, 3);
    }

    private static function burst(object $review, Carbon $time): bool
    {
        // One page load, several placements, even if each request came from a different network.
        return $review->page_id && DB::table('click_reviews')
            ->where('publisher_id', $review->publisher_id)->where('page_id', $review->page_id)
            ->whereBetween('created_at', [$time->copy()->subMinute(), $time->copy()->addMinute()])
            ->offset(2)->limit(1)->first() !== null;
    }

    private static function settle(Click $click, object $review, Carbon $time): void
    {
        $today = now('Asia/Baku')->toDateString();
        if (! config('reklam.delivery_enabled') || $time->lt(now()->subMinutes(15))
            || $time->copy()->timezone('Asia/Baku')->toDateString() !== $today) {
            return;
        }
        $ad = Ad::with('campaign')->find($click->ad_id);
        $unit = AdUnit::with('site.publisher', 'publisher')->find($click->ad_unit_id);
        $campaign = $ad?->campaign;
        if (! $campaign || $campaign->id !== $click->campaign_id || $campaign->advertiser_id !== $click->advertiser_id
            || $ad->status !== 'approved' || ! $unit?->isServable() || $unit->publisher_id !== $click->publisher_id
            || $unit->ad_format !== $ad->ad_format || $campaign->start_date?->toDateString() > $today
            || ($campaign->end_date && $campaign->end_date->toDateString() < $today)) {
            return;
        }
        Delivery::charge(['id' => $review->delivery_id, 'kind' => 'click', 'price' => (int) $review->price], $ad, $unit, 'click');
    }
}
