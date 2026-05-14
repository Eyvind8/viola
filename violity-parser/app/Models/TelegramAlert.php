<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelegramAlert extends Model
{
    protected $table = 'telegram_alerts';

    public $timestamps = false;

    protected $fillable = [
        'auction_id',
        'analysis_id',
        'verdict',
        'message',
        'sent_at',
    ];

    protected $casts = [
        'auction_id' => 'integer',
        'analysis_id' => 'integer',
        'sent_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class, 'auction_id');
    }

    public function analysis(): BelongsTo
    {
        return $this->belongsTo(AuctionAnalysis::class, 'analysis_id');
    }
}
