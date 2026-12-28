<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Site extends Model
{
    public const CATEGORY = 'in:news,commerce,classifieds,sports,services,technology,entertainment,other';

    public const LANGUAGE = 'in:az,en,ru,tr';

    protected $fillable = ['category', 'language',
        'publisher_id', 'name', 'url', 'host', 'status', 'verification_token', 'verified_at', 'approved_at', 'review_reason',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public static function hostOf(?string $url): string
    {
        return preg_replace('/^www\./', '', strtolower(parse_url((string) $url, PHP_URL_HOST) ?? ''));
    }

    /** Ads are served only on an approved, verified site of an approved publisher. */
    public function isServable(): bool
    {
        return $this->status === 'approved' && (bool) $this->verified_at && $this->publisher?->status === 'approved';
    }

    public function publisher()
    {
        return $this->belongsTo(Publisher::class);
    }

    public function adUnits()
    {
        return $this->hasMany(AdUnit::class);
    }

    public function impressions()
    {
        return $this->hasManyThrough(Impression::class, AdUnit::class);
    }

    public function clicks()
    {
        return $this->hasManyThrough(Click::class, AdUnit::class);
    }
}
