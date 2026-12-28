<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Publisher;
use App\Models\Site;
use App\Services\SiteVerification;
use Illuminate\Http\Request;

class SiteController extends Controller
{
    public function index(Request $request)
    {
        $publisher = $request->user()->publisher;
        if (! $publisher) {
            return response()->json(['data' => []]);
        }

        return response()->json(['data' => $publisher->sites()
            ->withCount(['adUnits', 'adUnits as active_ad_units_count' => fn ($q) => $q->where('status', 'active'), 'impressions', 'clicks'])
            ->withMax('adUnits as last_seen_at', 'last_seen_at')
            ->orderBy('created_at')->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'url' => 'required|url:http,https|max:255',
        ]);
        $host = Site::hostOf($data['url']);
        abort_unless($host, 422, 'Enter a full website address.');
        $user = $request->user();
        // Adding a first site makes the account a publisher.
        $publisher = $user->publisher()->first() ?? Publisher::create([
            'user_id' => $user->id, 'website_url' => $data['url'], 'website_name' => $data['name'],
            'verification_token' => bin2hex(random_bytes(24)),
        ]);
        abort_if($publisher->sites()->where('host', $host)->exists(), 422, 'This website is already in your account.');
        $site = $publisher->sites()->create([
            'name' => $data['name'], 'url' => $data['url'], 'host' => $host,
            'verification_token' => bin2hex(random_bytes(24)),
        ]);

        return response()->json(['data' => $site], 201);
    }

    public function show(Request $request, Site $site)
    {
        $this->authorizeOwner($request, $site);

        return response()->json(['data' => $site->loadCount(['adUnits', 'impressions', 'clicks'])]);
    }

    public function update(Request $request, Site $site)
    {
        $this->authorizeOwner($request, $site);
        $site->update($request->validate(['name' => 'required|string|max:255', 'category' => ['nullable', Site::CATEGORY], 'language' => ['nullable', Site::LANGUAGE]]));

        return response()->json(['data' => $site->fresh()]);
    }

    public function verify(Request $request, Site $site)
    {
        $this->authorizeOwner($request, $site);
        $records = app(SiteVerification::class)->records('_reklam.'.$site->host);
        abort_unless(in_array('reklam-verification='.$site->verification_token, $records, true), 422, 'Verification record was not found. DNS updates can take time.');
        $site->update(['verified_at' => now()]);

        return response()->json(['data' => $site->fresh()]);
    }

    public function resubmit(Request $request, Site $site)
    {
        $this->authorizeOwner($request, $site);
        abort_unless($site->status === 'rejected', 422);
        $site->update(['status' => 'pending']);

        return response()->json(['data' => $site->fresh()]);
    }

    private function authorizeOwner(Request $request, Site $site): void
    {
        abort_unless($request->user()->publisher?->id === $site->publisher_id, 404);
    }
}
