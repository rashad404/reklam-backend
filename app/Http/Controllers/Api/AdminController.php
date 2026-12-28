<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ad;
use App\Models\Advertiser;
use App\Models\Campaign;
use App\Models\Click;
use App\Models\Impression;
use App\Models\Publisher;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminController extends Controller
{
    public function dashboard(Request $request)
    {
        return response()->json(['data' => [
            'total_publishers' => Publisher::count(), 'total_advertisers' => Advertiser::count(),
            'total_impressions' => Impression::count(), 'total_clicks' => Click::count(),
            'total_sites' => Site::count(), 'pending_sites' => Site::where('status', 'pending')->count(), 'pending_ads' => Ad::where('status', 'pending')->count(),
        ]]);
    }

    public function sites(Request $request)
    {
        $request->validate(['status' => 'nullable|in:pending,approved,rejected,suspended']);

        return response()->json(['data' => Site::where('status', $request->query('status', 'pending'))->with('publisher.user:id,name,email')->latest()->paginate(20)]);
    }

    public function ads(Request $request)
    {
        $request->validate(['status' => 'nullable|in:pending,approved,rejected']);

        return response()->json(['data' => Ad::where('status', $request->query('status', 'pending'))->with('campaign.advertiser.user:id,name,email')->latest()->paginate(20)]);
    }

    public function approveSite(Request $request, Site $site)
    {
        return $this->decide($request, $site, 'site');
    }

    public function approveAd(Request $request, Ad $ad)
    {
        return $this->decide($request, $ad, 'ad');
    }

    private function decide(Request $request, $subject, string $type)
    {
        $data = $request->validate(['status' => 'required|in:approved,rejected'.($type === 'site' ? ',suspended' : ''), 'reason' => 'nullable|string|max:1000']);
        if ($data['status'] !== 'approved') {
            $request->validate(['reason' => 'required|string|min:3|max:1000']);
        }
        if ($type === 'site' && $data['status'] === 'approved') {
            abort_unless($subject->verified_at, 422, 'Verify site ownership before approval.');
        }
        DB::transaction(function () use ($request, $subject, $data, $type) {
            if ($type === 'ad') {
                Campaign::lockForUpdate()->findOrFail($subject->campaign_id);
                $current = Ad::lockForUpdate()->findOrFail($subject->id);
                abort_unless($current->getAttributes() === $subject->getAttributes(), 409);
                if ($data['status'] === 'approved' && $subject->replaces_id) {
                    Ad::where('campaign_id', $subject->campaign_id)->whereKey($subject->replaces_id)->delete();
                }
            }
            $subject->status = $data['status'];
            $subject->review_reason = $data['reason'] ?? null;
            if ($type === 'site') {
                $subject->approved_at = $data['status'] === 'approved' ? now() : null;
            }
            $subject->save();
            // A first approved site approves the account, which starts the publisher offer.
            if ($type === 'site' && $data['status'] === 'approved' && $subject->publisher->status !== 'approved') {
                $subject->publisher->update(['status' => 'approved', 'approved_at' => now(), 'review_reason' => null]);
            }
            DB::table('moderation_decisions')->insert(['actor_id' => $request->user()->id, 'subject_type' => $type, 'subject_id' => $subject->id, 'status' => $data['status'], 'reason' => $data['reason'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
        });

        return response()->json(['data' => $subject->fresh()]);
    }
}
