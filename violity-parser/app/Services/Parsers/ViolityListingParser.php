<?php

namespace App\Services\Parsers;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\DomCrawler\Crawler;

class ViolityListingParser
{
    private readonly DateTimeZone $tz;

    public function __construct(string $timezone = 'Europe/Kyiv')
    {
        $this->tz = new DateTimeZone($timezone);
    }

    /**
     * @return LotPreview[]
     */
    public function parse(string $html): array
    {
        $crawler = new Crawler($html);
        $now = new DateTimeImmutable('now', $this->tz);

        $parsed = $crawler->filter('article.lot')
            ->each(fn (Crawler $node) => $this->parseCard($node, $now));

        return array_values(array_filter($parsed, fn ($p) => $p !== null));
    }

    private function parseCard(Crawler $node, DateTimeImmutable $now): ?LotPreview
    {
        $id = $node->attr('id') ?? '';
        $lotId = (int) ltrim($id, 'item');
        if ($lotId === 0) {
            return null;
        }

        $class = $node->attr('class') ?? '';
        $classes = preg_split('/\s+/', trim($class));

        $url = $this->firstAttr($node, '.title a', 'href') ?? '';
        $title = $this->firstText($node, '.title a') ?? '';

        $currentBidStr = $this->firstText($node, '.price .current p') ?? '0';
        $currentBid = (int) preg_replace('/\D/', '', $currentBidStr);

        $bidsCount = (int) ($this->firstText($node, '.h .counters .bids') ?? '0');
        $watchersCount = (int) ($this->firstText($node, '.h .counters .watchers') ?? '0');

        $sellerUrl = $this->firstAttr($node, '.seller a', 'href');
        $sellerNick = $this->firstText($node, '.seller a u');
        $sellerId = $this->extractSellerId($sellerUrl);

        $imageUrl = $this->firstAttr($node, '.preview .img img', 'data-src')
            ?? $this->firstAttr($node, '.preview .img img', 'src');

        $endingNode = $node->filter('.time .ending');
        $endsAt = $this->parseEnding(
            label: $this->firstText($endingNode, 'b'),
            value: $this->firstText($endingNode, 'span'),
            now: $now,
        );
        if ($endsAt === null) {
            return null;
        }

        $createdStr = $this->firstText($node, '.time .created span');
        $createdAt = $this->parseFullDate($createdStr);

        $slug = $this->extractSlug($url, $lotId);

        return new LotPreview(
            lotId: $lotId,
            title: trim($title),
            url: $url,
            slug: $slug,
            currentBid: $currentBid,
            bidsCount: $bidsCount,
            watchersCount: $watchersCount,
            isBuyNow: in_array('buy_now', $classes, true),
            isMarketplace: in_array('marketplace', $classes, true),
            hasVideo: in_array('has_video', $classes, true),
            isNew: $node->filter('.mark_new')->count() > 0,
            isNoCounters: in_array('no_counters', $classes, true),
            sellerId: $sellerId,
            sellerNick: $sellerNick !== null ? trim($sellerNick) : null,
            imageUrl: $imageUrl,
            endsAt: $endsAt,
            createdAtViolity: $createdAt,
        );
    }

    /**
     * Парсит "сьогодні" / "завтра" / полную дату.
     *
     * Форматы:
     *   label=сьогодні  value="21:34:15"            → today at 21:34:15
     *   label=завтра    value="08:15:00"            → tomorrow at 08:15:00
     *   label=null      value="10.05.2026, 21:29:16" → точная дата
     *   label=null      value="21:34:15"            → today (fallback)
     */
    private function parseEnding(?string $label, ?string $value, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $value = $value !== null ? trim($value) : '';
        $label = $label !== null ? trim($label) : '';

        if ($value === '') {
            return null;
        }

        // Полная дата "DD.MM.YYYY, HH:MM:SS"
        if (preg_match('/^\d{2}\.\d{2}\.\d{4}/', $value)) {
            return $this->parseFullDate($value);
        }

        // Только время "HH:MM:SS"
        if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $value)) {
            return null;
        }

        $base = match (mb_strtolower($label)) {
            'сьогодні', 'сегодня' => $now,
            'завтра' => $now->modify('+1 day'),
            default => $now,
        };

        $time = strlen($value) === 5 ? $value . ':00' : $value;
        [$h, $m, $s] = array_map('intval', explode(':', $time));

        return $base->setTime($h, $m, $s);
    }

    private function parseFullDate(?string $str): ?DateTimeImmutable
    {
        if ($str === null || trim($str) === '') {
            return null;
        }

        $dt = DateTimeImmutable::createFromFormat('d.m.Y, H:i:s', trim($str), $this->tz);

        return $dt instanceof DateTimeImmutable ? $dt : null;
    }

    private function extractSellerId(?string $url): ?int
    {
        if ($url === null) {
            return null;
        }

        if (preg_match('#/vi(\d+)#', $url, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    private function extractSlug(string $url, int $lotId): ?string
    {
        if (preg_match('#/' . $lotId . '-([a-z0-9\-]+)#i', $url, $m)) {
            return $m[1];
        }

        return null;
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
}
