<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AdUnit extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'publisher_id', 'site_id', 'name', 'ad_format', 'website_url', 'page_url', 'status',
    ];

    public function publisher()
    {
        return $this->belongsTo(Publisher::class);
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    /** The host ads may appear on: the site's, or the legacy placement URL's. */
    public function servingHost(): string
    {
        return $this->site?->host ?: Site::hostOf($this->website_url);
    }

    public function isServable(): bool
    {
        return $this->status === 'active' && ($this->site
            ? $this->site->isServable()
            : $this->publisher?->status === 'approved' && (bool) $this->publisher->verified_at);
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
