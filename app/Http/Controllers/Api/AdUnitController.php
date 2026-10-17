<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdUnit;
use App\Models\Site;
use Illuminate\Http\Request;

class AdUnitController extends Controller
{
    public function index(Request $request)
    {
        $publisher = $request->user()->publisher;

        if (! $publisher) {
            return response()->json(['status' => 'error', 'message' => 'Not a publisher'], 403);
        }

        $request->validate(['site_id' => 'nullable|integer']);
        $adUnits = $publisher->adUnits()
            ->when($request->filled('site_id'), fn ($q) => $q->where('site_id', $request->site_id))
            ->with('site:id,name,host,status,verified_at')
            ->withCount(['impressions', 'clicks'])
            ->latest()
            ->paginate(20);

        return response()->json([
            'status' => 'success',
            'data' => $adUnits,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'ad_format' => 'required|in:banner_728x90,banner_300x250,banner_320x50,text',
            'site_id' => 'required|integer',
            'page_url' => 'nullable|url:http,https|max:255',
        ]);

        $publisher = $request->user()->publisher;

        if (! $publisher) {
            return response()->json(['status' => 'error', 'message' => 'Not a publisher'], 403);
        }

        // A placement belongs to one of the publisher's own sites; ads start once that site is approved and verified.
        $site = $publisher->sites()->find($request->site_id);
        abort_unless($site, 422, 'Placement must belong to one of your sites.');
        abort_if($request->filled('page_url') && Site::hostOf($request->page_url) !== $site->host, 422, 'The page must be on this site.');

        $adUnit = $publisher->adUnits()->create($request->only(['name', 'ad_format', 'page_url']) + [
            'site_id' => $site->id, 'website_url' => $site->url,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $adUnit,
        ], 201);
    }

    public function update(Request $request, AdUnit $adUnit)
    {
        $publisher = $request->user()->publisher;

        if (! $publisher || $adUnit->publisher_id !== $publisher->id) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'name' => 'sometimes|string|max:255',
            'status' => 'sometimes|in:active,paused',
            'page_url' => 'nullable|url:http,https|max:255',
        ]);

        $adUnit->update($request->only(['name', 'status', 'page_url']));

        return response()->json([
            'status' => 'success',
            'data' => $adUnit->fresh(),
        ]);
    }

    public function destroy(Request $request, AdUnit $adUnit)
    {
        $publisher = $request->user()->publisher;

        if (! $publisher || $adUnit->publisher_id !== $publisher->id) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $adUnit->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Ad unit deleted',
        ]);
    }

    public function code(Request $request, AdUnit $adUnit)
    {
        $publisher = $request->user()->publisher;

        if (! $publisher || $adUnit->publisher_id !== $publisher->id) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 403);
        }

        $code = '<div data-reklam data-format="'.str_replace('banner_', '', $adUnit->ad_format).'" data-unit="'.$adUnit->id.'"></div>'."\n"
            .'<script async src="'.e(config('reklam.embed_url')).'"></script>';

        return response()->json([
            'status' => 'success',
            'data' => [
                'embed_code' => $code,
                'ad_unit' => $adUnit,
            ],
        ]);
    }
}
