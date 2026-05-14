<?php

namespace App\Services\Parsers;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Symfony\Component\DomCrawler\Crawler;

class ViolityLotParser
{
    private readonly DateTimeZone $tz;

    public function __construct(string $timezone = 'Europe/Kyiv')
    {
        $this->tz = new DateTimeZone($timezone);
    }

    public function parse(string $html, ?int $expectedLotId = null): LotDetails
    {
        $crawler = new Crawler($html);

        $lotId = $this->extractLotId($crawler, $html, $expectedLotId);
        if ($lotId === null) {
            throw new RuntimeException('Could not extract lot_id from page');
        }

        $title = $this->firstText($crawler, 'h1') ?? '';
        $currentBid = $this->parseCurrentBid($crawler);
        $bidStep = $this->parseBidStep($html);

        // .about_lot_title — компактная сводка
        $aboutTitleText = $this->aboutTitleText($crawler);
        $bidsCount = $this->matchInt($aboutTitleText, '/Ставок:\s*(\d+)/u') ?? 0;
        $maxAutobid = $this->matchInt($aboutTitleText, '/Макс\.\s*ставка:\s*([\d\s]+)\s*грн/u');
        $watchersCount = $this->matchInt($aboutTitleText, '/Стежить за лотом:\s*(\d+)/u');
        $createdAt = $this->parseFullDate(
            $this->matchString($aboutTitleText, '/Додано:\s*(\d{2}\.\d{2}\.\d{4},?\s*\d{2}:\d{2}(?::\d{2})?)/u'),
        );

        // Продавец — структурные селекторы .user_seller + .sup_rating
        [$sellerNick, $sellerRating] = $this->parseSellerFromAboutTitle($crawler);
        $sellerId = $this->parseSellerId($crawler);

        // Структурированные поля .e*
        $material = $this->firstText($crawler, 'section.about_lot_txt .eMaterial');
        $condition = $this->firstText($crawler, 'section.about_lot_txt .eCondition');
        $restoration = $this->firstText($crawler, 'section.about_lot_txt .eRestoration');
        $defects = $this->firstText($crawler, 'section.about_lot_txt .eDefects');
        $location = $this->firstText($crawler, 'section.about_lot_txt .eLocation');
        $payment = $this->firstText($crawler, 'section.about_lot_txt .ePayment');
        $delivery = $this->firstText($crawler, 'section.about_lot_txt .eDelivery');
        $description = $this->firstText($crawler, 'section.about_lot_txt .eDescription');
        $metalCaption = $this->parseMetalCaption($crawler);

        // Фото
        $mainImageUrl = $this->firstAttr($crawler, 'meta[property="og:image"]', 'content');
        [$photos, $photoCount] = $this->parsePhotos($html, $lotId);

        return new LotDetails(
            lotId: $lotId,
            title: trim($title),
            currentBid: $currentBid,
            bidsCount: $bidsCount,
            watchersCount: $watchersCount,
            bidStep: $bidStep,
            maxAutobid: $maxAutobid,
            createdAtViolity: $createdAt,
            sellerId: $sellerId,
            sellerNick: $sellerNick,
            sellerRating: $sellerRating,
            material: $this->cleanText($material),
            condition: $this->cleanText($condition),
            restoration: $this->cleanText($restoration),
            defects: $this->cleanText($defects),
            location: $this->cleanText($location),
            payment: $this->cleanText($payment),
            delivery: $this->cleanText($delivery),
            description: $this->cleanText($description),
            metalCaption: $metalCaption,
            mainImageUrl: $mainImageUrl,
            photoCount: $photoCount,
            photos: $photos,
        );
    }

    private function extractLotId(Crawler $crawler, string $html, ?int $expected): ?int
    {
        // Сначала из URL og:url
        $ogUrl = $this->firstAttr($crawler, 'meta[property="og:url"]', 'content');
        if ($ogUrl !== null && preg_match('#/(\d{6,})-#', $ogUrl, $m)) {
            return (int) $m[1];
        }

        // Из window.appData.token (base64 JSON с lotId)
        if (preg_match('/"lotId":"(\d+)"/', $html, $m)) {
            return (int) $m[1];
        }

        return $expected;
    }

    private function parseCurrentBid(Crawler $crawler): int
    {
        // НАСТОЯЩАЯ current_bid — в зелёном .price_block.green .ticket .current
        // (НЕ в .grey — там max_bet от автобида)
        // На странице может быть 2 зелёных блока: первый плейсхолдер "0 грн", второй реальный.
        // Берём максимум из всех найденных.
        $candidates = $crawler->filter('.price_block.green .ticket .current')
            ->each(fn (Crawler $n) => (int) preg_replace('/\D/', '', $n->text()));

        $candidates = array_filter($candidates, fn ($v) => $v > 0);

        return $candidates !== [] ? max($candidates) : 0;
    }

    private function parseBidStep(string $html): ?int
    {
        if (preg_match('/Крок ціни від\s+(\d[\d\s]*)\s*грн/u', $html, $m)) {
            return (int) preg_replace('/\D/', '', $m[1]);
        }

        return null;
    }

    private function aboutTitleText(Crawler $crawler): string
    {
        $node = $crawler->filter('.about_lot_title');
        if ($node->count() === 0) {
            return '';
        }

        // text() склеит всё без пробелов — добавим пробелы между блоками
        $html = $node->first()->html();
        $withSpaces = preg_replace('/<\/(div|span|p|b|li)>/i', '$0 ', $html);

        return trim(html_entity_decode(strip_tags($withSpaces), ENT_QUOTES, 'UTF-8'));
    }

    /**
     * @return array{0: ?string, 1: ?float}
     */
    private function parseSellerFromAboutTitle(Crawler $crawler): array
    {
        $nick = $this->firstText($crawler, '.about_lot_title .user_seller span')
            ?? $this->firstText($crawler, '.user_seller span');

        $ratingText = $this->firstText($crawler, '.about_lot_title .sup_rating .link')
            ?? $this->firstText($crawler, '.sup_rating .link');

        $rating = null;
        if ($ratingText !== null) {
            $clean = str_replace(',', '.', preg_replace('/[^\d.,\-]/', '', $ratingText));
            if ($clean !== '') {
                $rating = (float) $clean;
            }
        }

        return [
            $nick !== null ? trim($nick) : null,
            $rating,
        ];
    }

    private function parseSellerId(Crawler $crawler): ?int
    {
        $link = $crawler->filter('.about_lot_title a[href*="/vi"]')->first();
        if ($link->count() === 0) {
            $link = $crawler->filter('a[href*="/ua/vi"]')->first();
        }

        if ($link->count() === 0) {
            return null;
        }

        $href = $link->attr('href') ?? '';
        if (preg_match('#/vi(\d+)#', $href, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    private function parseMetalCaption(Crawler $crawler): ?string
    {
        // Ищем .caption содержащий "Метал" + следующий sibling/inline текст
        $captions = $crawler->filter('section.about_lot_txt .caption');

        foreach ($captions as $domEl) {
            $text = trim($domEl->textContent);
            if (mb_strpos($text, 'Метал') === false) {
                continue;
            }

            // Часто структура: <div class="caption">Метал:</div><span>Срібло</span>
            // или: <div class="caption">Метал: Срібло</div>
            $value = trim(preg_replace('/^Метал:\s*/u', '', $text));
            if ($value !== '') {
                return $value;
            }

            // sibling-узел
            $next = $domEl->nextSibling;
            while ($next !== null) {
                $nextText = trim($next->textContent ?? '');
                if ($nextText !== '') {
                    return $nextText;
                }
                $next = $next->nextSibling;
            }
        }

        return null;
    }

    /**
     * @return array{0: string[], 1: int}  [photos, count]
     */
    private function parsePhotos(string $html, int $lotId): array
    {
        // HD-фото имеют pattern https://st.violity.com/auction/big/auctions/NN/NN/NN/N/{photo_id}.jpg
        preg_match_all('#https://st\.violity\.com/auction/big/auctions/[\d/]+/(\d+)\.jpg#i', $html, $m);

        $unique = array_values(array_unique($m[0] ?? []));

        return [$unique, count($unique)];
    }

    private function parseFullDate(?string $str): ?DateTimeImmutable
    {
        if ($str === null) {
            return null;
        }

        $str = trim($str);
        foreach (['d.m.Y, H:i:s', 'd.m.Y, H:i', 'd.m.Y H:i:s', 'd.m.Y H:i'] as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $str, $this->tz);
            if ($dt instanceof DateTimeImmutable) {
                return $dt;
            }
        }

        return null;
    }

    private function matchInt(string $haystack, string $pattern): ?int
    {
        if (preg_match($pattern, $haystack, $m)) {
            return (int) preg_replace('/\D/', '', $m[1]);
        }

        return null;
    }

    private function matchString(string $haystack, string $pattern): ?string
    {
        return preg_match($pattern, $haystack, $m) ? $m[1] : null;
    }

    private function firstText(Crawler $context, string $selector): ?string
    {
        $sub = $context->filter($selector);

        return $sub->count() > 0 ? $sub->first()->text() : null;
    }

    private function firstAttr(Crawler $context, string $selector, string $attr): ?string
    {
        $sub = $context->filter($selector);

        return $sub->count() > 0 ? $sub->first()->attr($attr) : null;
    }

    private function cleanText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = preg_replace('/\s+/u', ' ', trim($text));

        return $text === '' ? null : $text;
    }
}
