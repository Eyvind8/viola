<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Parsers\ViolityLotParser;

echo "=== TEST: unit-парсинг страницы лота (lot-hot.html, 32 ставки) ===\n\n";

$html = file_get_contents(__DIR__ . '/../fixtures/lot-hot.html');
$parser = new ViolityLotParser();
$d = $parser->parse($html);

echo "lot_id      = {$d->lotId}\n";
echo "title       = {$d->title}\n";
echo "current_bid = {$d->currentBid} грн\n";
echo "bids_count  = {$d->bidsCount}\n";
echo "watchers    = " . ($d->watchersCount ?? 'null') . "\n";
echo "bid_step    = " . ($d->bidStep ?? 'null') . "\n";
echo "max_autobid = " . ($d->maxAutobid ?? 'null') . "\n";
echo "created_at  = " . ($d->createdAtViolity?->format('Y-m-d H:i:s') ?? 'null') . "\n";
echo "seller_id   = " . ($d->sellerId ?? 'null') . "\n";
echo "seller_nick = " . ($d->sellerNick ?? 'null') . "\n";
echo "seller_rating= " . ($d->sellerRating ?? 'null') . "\n";
echo "\n--- структурированные поля ---\n";
echo "material    = " . ($d->material ?? 'null') . "\n";
echo "condition   = " . ($d->condition ?? 'null') . "\n";
echo "restoration = " . ($d->restoration ?? 'null') . "\n";
echo "defects     = " . ($d->defects ?? 'null') . "\n";
echo "location    = " . ($d->location ?? 'null') . "\n";
echo "payment     = " . substr($d->payment ?? 'null', 0, 80) . "\n";
echo "delivery    = " . substr($d->delivery ?? 'null', 0, 80) . "\n";
echo "metal_capt. = " . ($d->metalCaption ?? 'null') . "\n";
echo "\n--- описание (первые 200) ---\n";
echo substr($d->description ?? '', 0, 200) . "\n";
echo "\n--- фото ---\n";
echo "main_image  = " . ($d->mainImageUrl ?? 'null') . "\n";
echo "photo_count = {$d->photoCount}\n";
echo "первые 3 фото:\n";
foreach (array_slice($d->photos, 0, 3) as $p) {
    echo "  $p\n";
}
echo "\nOK\n";
