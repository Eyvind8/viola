<?php

namespace App\Models;

use App\Enums\Verdict;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Seller extends Model
{
    protected $table = 'violity_sellers';

    protected $fillable = [
        'seller_id',
        'nick',
        'url',
        'rating',
        'lots_seen_count',
        'analyzed_count',
        'skip_count',
        'pass_count',
        'ok_count',
        'good_count',
        'platinum_count',
        'avg_base_score',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'rating' => 'decimal:2',
        'lots_seen_count' => 'integer',
        'analyzed_count' => 'integer',
        'skip_count' => 'integer',
        'pass_count' => 'integer',
        'ok_count' => 'integer',
        'good_count' => 'integer',
        'platinum_count' => 'integer',
        'avg_base_score' => 'float',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function auctions(): HasMany
    {
        return $this->hasMany(Auction::class, 'seller_id', 'seller_id');
    }

    public function incrementVerdict(Verdict $verdict): void
    {
        $column = match ($verdict) {
            Verdict::Skip => 'skip_count',
            Verdict::Pass => 'pass_count',
            Verdict::Ok => 'ok_count',
            Verdict::Good => 'good_count',
            Verdict::Platinum => 'platinum_count',
            default => null,
        };

        if ($column !== null) {
            $this->increment($column);
        }
    }
}
