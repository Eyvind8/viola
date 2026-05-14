<?php

namespace App\Models;

use App\Enums\Verdict;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuctionAnalysis extends Model
{
    protected $table = 'auction_analyses';

    public const STATUS_PENDING = 'pending';
    public const STATUS_ANALYZING = 'analyzing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'auction_id',
        'base_score',
        'score_breakdown',
        'ai_analysis',
        'price_comparison',
        'market_price_uah',
        'margin_percent',
        'profit_uah',
        'risk_score',
        'verdict',
        'status',
        'analyzed_at_bid',
        're_analyzed_count',
        'analyzed_at',
    ];

    protected $casts = [
        'auction_id' => 'integer',
        'base_score' => 'integer',
        'score_breakdown' => 'array',
        'ai_analysis' => 'array',
        'price_comparison' => 'array',
        'market_price_uah' => 'decimal:2',
        'margin_percent' => 'decimal:2',
        'profit_uah' => 'decimal:2',
        'risk_score' => 'integer',
        'verdict' => Verdict::class,
        'analyzed_at_bid' => 'integer',
        're_analyzed_count' => 'integer',
        'analyzed_at' => 'datetime',
    ];

    public function auction(): BelongsTo
    {
        return $this->belongsTo(Auction::class, 'auction_id');
    }

    public function scopeOfVerdict(Builder $query, Verdict|array $verdicts): Builder
    {
        $values = is_array($verdicts)
            ? array_map(fn (Verdict $v) => $v->value, $verdicts)
            : [$verdicts->value];

        return $query->whereIn('verdict', $values);
    }

    public function scopeAlertable(Builder $query): Builder
    {
        return $query->ofVerdict([Verdict::Platinum, Verdict::Good])
            ->where('status', self::STATUS_COMPLETED);
    }
}
