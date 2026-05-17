<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Auction;
use App\Services\PriceComparison\AuctionVerdictEngine;

echo "=== TEST: AI-based AuctionVerdictEngine ===\n\n";

// Берём 3 лота для разнообразия: с самым высоким bid, активный с малым bid, и средний
$auctions = collect()
    ->merge(Auction::whereNotNull('e_description')->orderByDesc('current_bid')->limit(1)->get())
    ->merge(Auction::active()->where('bids_count', 0)->orderBy('ends_at')->limit(1)->get())
    ->merge(Auction::active()->where('bids_count', '>', 5)->orderBy('ends_at')->limit(1)->get())
    ->unique('id');

if ($auctions->isEmpty()) {
    echo "Нет подходящих лотов\n";
    exit(1);
}

$engine = app(AuctionVerdictEngine::class);

foreach ($auctions as $auction) {
    echo "═══════════════════════════════════════════════════════════════\n";
    echo "lot_id={$auction->lot_id} bid={$auction->current_bid} UAH | bids={$auction->bids_count} | watchers={$auction->watchers_count}\n";
    echo "title: {$auction->title}\n";
    echo "metal: " . ($auction->metal_caption ?? '-') . " | location: " . ($auction->e_location ?? '-') . "\n";

    $t0 = microtime(true);
    $result = $engine->evaluate($auction);
    $dt = microtime(true) - $t0;

    echo sprintf("[%.2fs] verdict=%s base_score=%d risk=%d\n",
        $dt, $result['verdict']->value, $result['base_score'], $result['risk_score']);

    $ai = $result['ai_analysis'];
    if ($ai !== null) {
        echo "AI ({$ai['provider']}):\n";
        echo "  coin_type: " . ($ai['coin_type'] ?? '-') . " (year " . ($ai['year'] ?? '?') . ", " . ($ai['country'] ?? '?') . ")\n";
        echo "  rarity: " . ($ai['rarity'] ?? '?') . "/10 | auth_risk: " . ($ai['authenticity_risk'] ?? '?') . " | desc_quality: " . ($ai['description_quality'] ?? '?') . "\n";
        echo "  estimated_market_uah: " . number_format((float)($ai['estimated_market_price_uah'] ?? 0), 0, '.', ' ') . "\n";
        echo "  estimated_western_usd: " . number_format((float)($ai['estimated_western_price_usd'] ?? 0), 0, '.', ' ') . "\n";
        if (!empty($ai['warnings'])) {
            echo "  warnings: " . implode('; ', $ai['warnings']) . "\n";
        }
    }

    if ($result['margin_percent'] !== null) {
        echo sprintf("VERDICT: market=%s UAH | margin=%+.1f%% | profit=%+.0f UAH\n",
            number_format($result['market_price_uah'], 0, '.', ' '),
            $result['margin_percent'],
            $result['profit_uah']);
    }
    echo "\n";
}
