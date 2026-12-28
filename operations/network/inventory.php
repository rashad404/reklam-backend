<?php

// Run as ugn from the active Laravel backend. New units start paused.
use App\Models\Publisher;
use App\Models\Site;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$hosts = json_decode(file_get_contents(__DIR__.'/placements.json'), true, flags: JSON_THROW_ON_ERROR);
$inventory = json_decode(file_get_contents(__DIR__.'/inventory.json'), true, flags: JSON_THROW_ON_ERROR);
if (array_keys($inventory) !== array_keys($hosts)) {
    throw new RuntimeException('Rebuild inventory with generate.cjs before provisioning');
}
$output = DB::transaction(function () use ($hosts, $inventory) {
    $publisher = Publisher::where('user_id', 4)->where('status', 'approved')->lockForUpdate()->findOrFail(1);
    $slots = [];
    foreach ($hosts as $host => $entry) {
        if (! preg_match('/^[a-z]+\.(az|tv|com|biz)$/D', $host) || $host === 'metbuat.az') {
            throw new RuntimeException('Unexpected domain');
        }
        $site = Site::where('host', $host)->first();
        if (! $site) {
            $site = $publisher->sites()->create(['name' => $host, 'host' => $host, 'status' => 'pending', 'url' => 'https://'.$host, 'verification_token' => bin2hex(random_bytes(24))]);
        }
        if ($site->publisher_id !== $publisher->id || ! in_array($site->status, ['approved', 'pending'], true)) {
            throw new RuntimeException("Review $host");
        }
        foreach ($inventory[$host] as $key) {
            if (! preg_match('/^(?:[23]:)?(728x90|320x50)$|^rail:(300x250)$/D', $key)) {
                throw new RuntimeException("Unexpected placement on $host");
            }
            $format = str_contains($key, ':') ? explode(':', $key)[1] : $key;
            $unit = $site->adUnits()->firstOrCreate(['name' => "$host - $key", 'ad_format' => 'banner_'.$format], [
                'publisher_id' => $publisher->id, 'website_url' => $site->url, 'status' => 'paused',
                'page_url' => 'https://'.$host.($host === 'elek.tv' ? '/az/haqqimizda' : '/'),
            ]);
            $slots[$host][$key] = $unit->id;
        }
    }

    return $slots;
});
echo json_encode($output, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
