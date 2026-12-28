<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ad;
use App\Models\AdUnit;
use App\Models\Campaign;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkspaceController extends Controller
{
    public function inventory()
    {
        return response()->json(['data' => Site::where('status', 'approved')->whereNotNull('verified_at')->whereHas('publisher', fn ($q) => $q->where('status', 'approved'))->whereHas('adUnits', fn ($q) => $q->where('status', 'active'))->with(['adUnits' => fn ($q) => $q->where('status', 'active')->select('site_id', 'ad_format')])->orderBy('host')->get(['id', 'host', 'category', 'language'])->map(fn ($s) => ['host' => $s->host, 'category' => $s->category, 'language' => $s->language, 'formats' => $s->adUnits->pluck('ad_format')])]);
    }

    public function source(Request $request, Campaign $campaign)
    {
        abort_unless($campaign->advertiser_id === $request->user()->advertiser?->id, 403);
        $input = $request->validate(['domain' => 'required|string|max:255', 'excluded' => 'required|boolean']);

        return DB::transaction(function () use ($input, $campaign) {
            $c = Campaign::lockForUpdate()->findOrFail($campaign->id);
            $rules = $c->targeting_json ?? [];
            $domain = $input['domain'];
            $exclude = $rules['exclude'] ?? [];
            if ($input['excluded']) {
                abort_if(in_array($domain, $rules['include'] ?? [], true), 422);
                $units = DB::table('impressions')->where('campaign_id', $c->id)->select('ad_unit_id');
                abort_unless(AdUnit::withTrashed()->with('site')->whereIn('id', $units)->get()->contains(fn ($u) => $u->servingHost() === $domain), 403);
                $exclude = array_unique([...$exclude, $domain]);
                abort_if(count($exclude) > 200, 422);
            } else {
                $exclude = array_diff($exclude, [$domain]);
            }
            $rules['exclude'] = array_values($exclude);
            $c->update(['targeting_json' => $rules]);

            return response()->json(['status' => 'success']);
        });
    }

    public function block(Request $request)
    {
        $p = $request->user()->publisher;
        abort_unless($p, 403);
        $input = $request->validate(['domain' => 'required|string|max:255', 'blocked' => 'required|boolean']);
        $key = ['domain' => $input['domain'], 'publisher_id' => $p->id];
        if ($input['blocked']) {
            $shown = DB::table('impressions')->where('publisher_id', $p->id)->select('ad_id');
            $allowed = Ad::withTrashed()->whereIn('id', $shown)->pluck('destination_url')->contains(fn ($url) => Site::hostOf($url) === $input['domain']);
            abort_unless($allowed, 403);
            DB::table('publisher_blocks')->insertOrIgnore($key);
        } else {
            DB::table('publisher_blocks')->where($key)->delete();
        }

        return response()->json(['status' => 'success']);
    }

    public function duplicate(Request $request, Campaign $campaign)
    {
        abort_unless($campaign->advertiser_id === $request->user()->advertiser?->id, 403);

        return DB::transaction(function () use ($campaign) {
            $copy = $campaign->replicate(['spent', 'start_date', 'end_date', 'request_key', 'status']);
            $copy->name = Str::limit($campaign->name, 110, '').' (2)';
            $copy->request_key = Str::uuid()->toString();
            $copy->status = 'draft';
            $copy->save();
            foreach ($campaign->ads->sortByDesc('id')->unique('ad_format') as $ad) {
                $copy->ads()->create($ad->only('ad_format', 'title', 'description', 'image_url', 'destination_url') + ['status' => 'pending']);
            }

            return response()->json(['data' => ['id' => $copy->id]], 201);
        });
    }

    public function report(Request $r, string $role)
    {
        $pub = $role === 'publisher';
        $owner = $r->user()->{$role};
        abort_unless($owner, 403);
        $r->validate(['from' => 'date_format:Y-m-d', 'to' => 'date_format:Y-m-d', 'archive' => 'boolean']);
        $now = now('Asia/Baku');
        $from = Carbon::parse($r->query('from', $now->toDateString()), 'Asia/Baku')->startOfDay();
        $to = Carbon::parse($r->query('to', $now->toDateString()), 'Asia/Baku')->startOfDay();
        abort_if($to->lt($from) || $from->diffInDays($to) > 92 || $to->gt($now), 422);
        $start = $from->copy()->utc();
        $end = $to->copy()->addDay()->utc();
        $archive = $r->boolean('archive');
        $items = $pub ? $owner->sites()->orderBy('host')->get(['id', 'host', 'name', 'status', 'verified_at']) : $owner->campaigns()->when($archive, fn ($q) => $q->withTrashed())->with('ads')->orderByDesc('id')->get();
        $ids = $items->pluck('id');
        $time = DB::getDriverName() === 'sqlite' ? "DATE(created_at, '+4 hours')" : 'DATE(DATE_ADD(created_at, INTERVAL 4 HOUR))';
        $events = [];
        foreach (['impressions', 'clicks', 'ad_charges'] as $table) {
            $q = DB::table($table)->where($role.'_id', $owner->id)->where('created_at', '>=', $start)->where('created_at', '<', $end);
            if (! $pub) {
                $q->whereIn('campaign_id', $ids);
            }
            $cols = ['ad_unit_id', 'campaign_id', 'ad_id'];
            $metrics = $table === 'ad_charges' ? 'sum(net) as net,sum('.($pub ? 'net' : 'cost').') as amount, sum(case when kind=\'click\' then 1 else 0 end) as paid,sum(case when kind=\'click\' then cost else 0 end) as click_cost' : 'count(*) as '.$table.',max(created_at) as latest';
            foreach ($q->select($cols)->selectRaw("$time as day, $metrics")->groupBy(...$cols)->groupByRaw($time)->get() as $row) {
                $key = implode(':', [$row->day, $row->campaign_id, $row->ad_unit_id, $row->ad_id]);
                $events[$key] ??= ['day' => $row->day, 'campaign' => $row->campaign_id, 'unit' => $row->ad_unit_id, 'ad' => $row->ad_id, 'impressions' => 0, 'clicks' => 0, 'amount' => 0, 'paid' => 0];
                if ($table === 'ad_charges') {
                    $events[$key]['amount'] = (float) $row->amount;
                    $events[$key]['paid'] = (int) $row->paid;
                    if (! $pub) {
                        $events[$key]['net'] = (float) $row->net;
                        $events[$key]['click_cost'] = (float) $row->click_cost;
                    }
                } else {
                    $events[$key][$table] = (int) $row->$table;
                    if ($table === 'impressions') {
                        $events[$key]['last'] = $row->latest;
                    }
                }
            }
        }
        $units = AdUnit::withTrashed()->with('site:id,host')->when($pub, fn ($q) => $q->where('publisher_id', $owner->id), fn ($q) => $q->whereIn('id', array_column($events, 'unit')))->get()->keyBy('id');
        $owned = $r->user()->publisher?->id;
        $creatives = Ad::withTrashed()->whereIn('id', array_column($events, 'ad'))->get()->keyBy('id');
        $ownCampaigns = $pub ? $r->user()->advertiser?->campaigns()->withTrashed()->pluck('id')->all() : [];
        $epoch = Carbon::parse(DB::table('report_epochs')->value('started_at'), 'UTC')->timezone('Asia/Baku');
        $links = [];
        foreach ($events as $row) {
            $unit = $units->get($row['unit']);
            $ad = $creatives->get($row['ad']);
            $row['site'] = $unit?->servingHost();
            $row['format'] = $unit?->ad_format;
            $row['target'] = Site::hostOf($ad?->destination_url);
            $row['image'] = $ad?->image_url;
            $row['title'] = $ad?->title;
            $row['site_id'] = $unit && $unit->publisher_id === $owned ? $unit->site_id : null;
            if ($pub && ! in_array($row['campaign'], $ownCampaigns ?? [], true)) {
                $row['campaign'] = null;
            }
            if (! $pub && ! $row['site_id']) {
                $row['unit'] = null;
                unset($row['net']);
            }
            $row['tracked'] = $row['day'] >= $epoch->toDateString();
            $links[] = $row;
        }
        $slots = [];
        $blocks = [];
        if ($pub) {
            $signals = DB::table('slot_activity')->whereIn('ad_unit_id', $units->keys())->whereBetween('day', [$from->toDateString(), $to->toDateString()])->selectRaw('ad_unit_id,sum(requests) as requests,sum(fills) as fills,sum(renders) as renders,sum(views) as views')->groupBy('ad_unit_id')->get()->keyBy('ad_unit_id');
            $seen = DB::table('slot_activity')->whereIn('ad_unit_id', $units->keys())->selectRaw('ad_unit_id,max(last_render) as seen')->groupBy('ad_unit_id')->pluck('seen', 'ad_unit_id');
            foreach ($units as $unit) {
                if ($unit->trashed()) {
                    continue;
                }
                $signal = $signals->get($unit->id);
                $slots[] = $unit->only('id', 'name', 'site_id', 'ad_format', 'status', 'last_seen_at') + ['last_render' => $seen[$unit->id] ?? null, 'requests' => (int) ($signal->requests ?? 0), 'fills' => (int) ($signal->fills ?? 0), 'views' => (int) ($signal->views ?? 0), 'renders' => (int) ($signal->renders ?? 0)];
            }
            $blocks = DB::table('publisher_blocks')->where('publisher_id', $owner->id)->pluck('domain');
        }
        $days = (int) $from->diffInDays($to) + 1;
        $previousStart = $start->copy()->subDays($days);
        $previousEnd = $to->isSameDay($now) ? $now->copy()->utc()->subDays($days) : $start;
        $previous = $previousStart->lt(Carbon::parse(DB::table('report_epochs')->value('started_at'), 'UTC')) ? null :
          DB::table('ad_charges')->where($role.'_id', $owner->id)->when(! $pub, fn ($q) => $q->whereIn('campaign_id', $ids))->where('created_at', '>=', $previousStart)->where('created_at', '<', $previousEnd)->sum($pub ? 'net' : 'cost');

        return response()->json(['data' => ['previous' => $previous, 'items' => $items, 'links' => $links, 'balance' => $owner->balance, 'blocks' => $blocks, 'slots' => $slots, 'epoch' => Carbon::parse(DB::table('report_epochs')->value('started_at'), 'UTC')->timezone('Asia/Baku')->toDateTimeString(), 'updated' => $now->toDateTimeString(), 'from' => $from->toDateString(), 'to' => $to->toDateString()]])->header('Cache-Control', 'private, no-store');
    }
}
