<?php

namespace App\Console\Commands;

use App\Services\ClickQuality;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReviewTraffic extends Command
{
    protected $signature = 'traffic:review';

    protected $description = 'Review pending CPC deliveries after allowing time for delayed browser signals';

    public function handle(): int
    {
        $pending = DB::table('click_reviews')->where('status', 'pending');
        $ids = (clone $pending)->where('created_at', '<=', now()->subSeconds(90))
            ->orderBy('created_at')->orderBy('id')->limit(1000)->pluck('id');
        $failed = 0;
        foreach ($ids as $id) {
            try {
                ClickQuality::review($id);
            } catch (\Throwable $e) {
                report($e);
                $failed++;
            }
        }
        $this->info('Reviewed '.($ids->count() - $failed).', failed '.$failed.', pending '.$pending->count());

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
