<?php
require __DIR__ . '/../../vendor/autoload.php';
$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Symfony\Component\DomCrawler\Crawler;

$html = file_get_contents(__DIR__ . '/../fixtures/lot-hot.html');
$crawler = new Crawler($html);

echo "=== диагностика .price_block ===\n";
$blocks = $crawler->filter('.price_block');
echo "всего .price_block: " . $blocks->count() . "\n";
foreach ($blocks as $i => $node) {
    $c = $node->getAttribute('class');
    $text = trim(preg_replace('/\s+/', ' ', $node->textContent));
    echo "  [$i] class=\"$c\"\n      text=" . substr($text, 0, 150) . "\n";
}

echo "\n=== все .current на странице ===\n";
$currents = $crawler->filter('.current');
echo "всего .current: " . $currents->count() . "\n";
foreach ($currents as $i => $node) {
    $parent = $node->parentNode->getAttribute('class') ?? '';
    $grandparent = $node->parentNode->parentNode->getAttribute('class') ?? '';
    $ancestor = $node->parentNode->parentNode->parentNode->getAttribute('class') ?? '';
    $text = trim(preg_replace('/\s+/', ' ', $node->textContent));
    echo "  [$i] text=\"$text\"\n      parent=$parent | grand=$grandparent | great=$ancestor\n";
}

echo "\n=== .about_lot_title raw HTML (первые 1500) ===\n";
$at = $crawler->filter('.about_lot_title');
if ($at->count() > 0) {
    echo substr($at->first()->html(), 0, 1500) . "\n";
}

echo "\n=== поиск 'Yuriy' в HTML ===\n";
if (preg_match_all('/Yuriy\d*[^A-Za-z]{0,3}\([^)]+\)/u', $html, $m)) {
    foreach (array_slice($m[0], 0, 5) as $hit) {
        echo "  '$hit'\n";
    }
}
