<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Auction extends Model
{
    protected $table = 'violity_auctions';

    public const STATUS_ACTIVE = 'active';
    public const STATUS_ENDED = 'ended';
    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'lot_id',
        'title',
        'url',
        'slug',
        'current_bid',
        'start_price',
        'buy_now_price',
        'bid_step',
        'currency',
        'bids_count',
        'watchers_count',
        'is_buy_now',
        'is_marketplace',
        'has_video',
        'is_new',
        'seller_id',
        'seller_nick',
        'e_material',
        'e_condition',
        'e_restoration',
        'e_defects',
        'e_location',
        'e_payment',
        'e_delivery',
        'e_description',
        'metal_caption',
        'image_url',
        'photo_count',
        'raw_data',
        'created_at_violity',
        'ends_at',
        'last_bid_at',
        'last_seen_at',
        'last_lot_fetch_at',
        'status',
        'alert_sent',
    ];

    protected $casts = [
        'current_bid' => 'integer',
        'start_price' => 'integer',
        'buy_now_price' => 'integer',
        'bid_step' => 'integer',
        'bids_count' => 'integer',
        'watchers_count' => 'integer',
        'is_buy_now' => 'boolean',
        'is_marketplace' => 'boolean',
        'has_video' => 'boolean',
        'is_new' => 'boolean',
        'alert_sent' => 'boolean',
        'seller_id' => 'integer',
        'photo_count' => 'integer',
        'raw_data' => 'array',
        'created_at_violity' => 'datetime',
        'ends_at' => 'datetime',
        'last_bid_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'last_lot_fetch_at' => 'datetime',
    ];

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class, 'seller_id', 'seller_id');
    }

    public function analyses(): HasMany
    {
        return $this->hasMany(AuctionAnalysis::class, 'auction_id');
    }

    public function latestAnalysis(): HasOne
    {
        return $this->hasOne(AuctionAnalysis::class, 'auction_id')->latestOfMany();
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(TelegramAlert::class, 'auction_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeEndingWithin(Builder $query, int $minutes): Builder
    {
        return $query->where('ends_at', '<=', now()->addMinutes($minutes))
            ->where('ends_at', '>', now());
    }

    public function scopeNotAlerted(Builder $query): Builder
    {
        return $query->where('alert_sent', false);
    }
}
