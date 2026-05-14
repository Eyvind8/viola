<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Jobs\AnalyzeAuctionJob;
use App\Models\Auction;
use App\Models\AuctionAnalysis;
use App\Services\Parsers\ViolityAuctionSaver;
use App\Services\Parsers\ViolityFetcher;
use App\Services\Parsers\ViolityLotParser;
use App\Services\PriceComparison\AuctionVerdictEngine;

echo "=== Контрольный прогон AnalyzeAuctionJob на 3 активных лотах ===\n\n";

$candidates = Auction::active()
    ->where('ends_at', '<=', now()->addHours(4))
    ->orderBy('ends_at')
    ->limit(3)
    ->get();

echo "Кандидаты: {$candidates->count()}\n\n";

foreach ($candidates as $a) {
    echo "→ lot_id={$a->lot_id} ends_at={$a->ends_at} bid={$a->current_bid} bids={$a->bids_count}\n";
    echo "  title: {$a->title}\n";

    $job = new AnalyzeAuctionJob($a->id);
    $t0 = microtime(true);
    $job->handle(
        fetcher: app(ViolityFetcher::class),
        lotParser: app(ViolityLotParser::class),
        saver: app(ViolityAuctionSaver::class),
        engine: app(AuctionVerdictEngine::class),
    );
    $dt = microtime(true) - $t0;

    $analysis = AuctionAnalysis::where('auction_id', $a->id)->first();
    $a->refresh();
    $verdict = $analysis?->verdict?->value ?? '?';
    $score = $analysis?->base_score ?? '?';
    $margin = $analysis?->margin_percent ?? null;
    $market = $analysis?->market_price_uah ?? null;

    echo sprintf(
        "  [%.1fs] verdict=%s score=%s margin=%s market=%s\n",
        $dt,
        $verdict,
        $score,
        $margin !== null ? sprintf('%+.1f%%', $margin) : '-',
        $market !== null ? number_format($market, 0) . ' UAH' : '-',
    );
    echo "  material={$a->metal_caption} location=" . ($a->e_location ?? '-') . "\n\n";
}

echo "--- сводка БД ---\n";
$total = Auction::count();
$active = Auction::active()->count();
$analyzed = AuctionAnalysis::where('status', AuctionAnalysis::STATUS_COMPLETED)->count();
$byVerdict = AuctionAnalysis::selectRaw('verdict, COUNT(*) c')->groupBy('verdict')->pluck('c', 'verdict')->toArray();

echo "auctions total={$total}, active={$active}\n";
echo "analyses completed={$analyzed}\n";
echo "by verdict: " . json_encode($byVerdict) . "\n";

echo "\nOK\n";
