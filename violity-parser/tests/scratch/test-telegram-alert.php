<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Contracts\AlertNotifierInterface;
use App\Enums\Verdict;
use App\Models\Auction;
use App\Models\AuctionAnalysis;

// Берём первый активный лот, создаём для него синтетический PLATINUM analysis
$auction = Auction::active()->orderBy('ends_at')->first();
if (!$auction) {
    echo "no active auction in DB\n";
    exit(1);
}

echo "test on auction lot_id={$auction->lot_id} title={$auction->title}\n";

$analysis = AuctionAnalysis::updateOrCreate(
    ['auction_id' => $auction->id],
    [
        'base_score' => 85,
        'score_breakdown' => ['synthetic' => true],
        'price_comparison' => ['note' => 'synthetic test'],
        'market_price_uah' => 50000,
        'margin_percent' => 450.5,
        'profit_uah' => 35000,
        'risk_score' => 25,
        'verdict' => Verdict::Platinum,
        'status' => AuctionAnalysis::STATUS_COMPLETED,
        'analyzed_at_bid' => $auction->current_bid,
        'analyzed_at' => now(),
    ],
);

echo "analysis id={$analysis->id} verdict={$analysis->verdict->value}\n";

// Прямой вызов notify
$notifier = app(AlertNotifierInterface::class);
$ok = $notifier->notify($auction, $analysis);
echo "Telegram alert: " . ($ok ? "SENT" : "FAILED") . "\n";

if ($ok) {
    $auction->alert_sent = true;
    $auction->save();
    echo "auction marked alert_sent=1\n";
}
