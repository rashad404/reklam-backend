<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Ad extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'campaign_id', 'title', 'description', 'image_url',
        'destination_url', 'ad_format', 'status',
    ];

    public function revise(array $values): self
    {
        $this->fill($values);
        if (! $this->isDirty()) {
            return $this;
        }
        $next = $this;
        if ($this->status === 'approved') {
            $next = $this->replicate();
            $next->replaces_id = $this->id;
        }
        $next->status = 'pending';
        $next->review_reason = null;
        $next->save();

        return $next;
    }

    public function campaign()
    {
        return $this->belongsTo(Campaign::class);
    }

    public function impressions()
    {
        return $this->hasMany(Impression::class);
    }

    public function clicks()
    {
        return $this->hasMany(Click::class);
    }
}
