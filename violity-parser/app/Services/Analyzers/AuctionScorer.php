<?php

namespace App\Services\Analyzers;

use App\Models\Auction;

/**
 * Heuristic 0-100 scoring аукционного лота.
 * Адаптация CoinBaseScorer под аукционную модель:
 *   - убрано: repost detection, age limit (на аукционе deadline сам это решает),
 *             price_too_high (high bid = нормально для премиум-лота),
 *             scoreByAge (created_at_violity не важно — важен ends_at)
 *   - добавлено: bids_count, watchers, seller_rating-логика
 */
class AuctionScorer
{
    public const MIN_SCORE = 40;

    private const FAKE_WORDS = [
        'копия', 'реплика', 'сувенир', 'подделка', 'фальш',
        'игрушка', 'украшение', 'пластик',
        'копія', 'репліка', 'сувенір', 'підробка', 'іграшка', 'прикраса',
    ];

    private const EXPERT_WORDS = [
        'unc', 'xf', ' au ', 'ms65', 'ms63', 'proof', 'мінт', 'mint',
        'нумізмат', 'нумізматика', 'нумизмат', 'нумизматика', 'pcgs', 'ngc',
    ];

    private const CATALOG_WORDS = [
        'по каталогу', 'каталожна', 'каталожная', 'цена по каталогу',
        'ціна по каталогу', 'каталожна ціна',
    ];

    private const QUANTITY_WORDS = [
        'много', '50+', '100+', 'набор', 'альбом',
        'коллекция', 'лот', 'кучка', 'граммы',
        'багато', 'набір', 'колекція', 'грами', 'грамів',
    ];

    private const UNSURE_WORDS = [
        'не разбираюсь', 'не знаю', 'не уверен', 'наследство',
        'от бабушки', 'старый', 'забытый', 'неизвестно',
        'що це', 'невідомо', 'допоможіть визначити', 'не знаю що',
        'не розбираюсь', 'спадщина', 'від бабусі', 'забутий',
    ];

    private const VALUE_WORDS = [
        'ссср', 'монета', 'серебро', '925', 'коллекция',
        'царская', 'империя', 'золотая', 'редкая', 'старая',
        'срср', 'монети', 'срібло', 'срібна', 'срібний',
        'колекція', 'колекційна', 'золота', 'золотий',
        'рідкісна', 'рідкісний', 'стара', 'старий',
    ];

    private const RARE_ERA_WORDS = [
        'унр', 'гетьман', 'царський', 'царская', 'імперія',
        '1700', '1750', '1800', '1850', '1860', '1870', '1880', '1890',
        'рубль', 'рублі', 'рублів', 'полтина', 'копійка',
    ];

    public function score(Auction $auction): int
    {
        return $this->scoreDetailed($auction)['total'];
    }

    public function scoreDetailed(Auction $auction): array
    {
        $breakdown = [
            'total' => 0,
            'early_exit' => null,
            'components' => [
                'keywords' => 0,
                'metal_caption' => 0,
                'bids' => 0,
                'watchers' => 0,
                'seller' => 0,
            ],
            'matched_keywords' => [
                'fake' => [],
                'expert' => [],
                'catalog' => [],
                'value' => [],
                'rare_era' => [],
                'quantity' => [],
                'unsure' => [],
            ],
        ];

        $text = mb_strtolower(
            ($auction->title ?? '') . ' '
            . ($auction->e_description ?? '') . ' '
            . ($auction->e_condition ?? '')
        );

        // Early exits

        $fakeMatches = $this->findMatches($text, self::FAKE_WORDS);
        if ($fakeMatches !== []) {
            $breakdown['early_exit'] = 'fake_word';
            $breakdown['matched_keywords']['fake'] = $fakeMatches;
            return $breakdown;
        }

        if ($auction->photo_count === 0 && $auction->image_url === null) {
            $breakdown['early_exit'] = 'no_photos';
            return $breakdown;
        }

        $expertMatches = $this->findMatches($text, self::EXPERT_WORDS);
        if ($expertMatches !== []) {
            $breakdown['early_exit'] = 'expert_word';
            $breakdown['matched_keywords']['expert'] = $expertMatches;
            return $breakdown;
        }

        $catalogMatches = $this->findMatches($text, self::CATALOG_WORDS);
        if ($catalogMatches !== []) {
            $breakdown['early_exit'] = 'catalog_word';
            $breakdown['matched_keywords']['catalog'] = $catalogMatches;
            return $breakdown;
        }

        // Scoring components

        $breakdown['components']['keywords'] = $this->scoreByKeywords($text, $breakdown['matched_keywords']);
        $breakdown['components']['metal_caption'] = $this->scoreByMetal($auction->metal_caption);
        $breakdown['components']['bids'] = $this->scoreByBids($auction->bids_count, $auction);
        $breakdown['components']['watchers'] = $this->scoreByWatchers($auction->watchers_count, $auction->bids_count);
        $breakdown['components']['seller'] = $this->scoreBySeller($auction);

        $total = (int) array_sum($breakdown['components']);
        $breakdown['total'] = min(max($total, 0), 100);

        return $breakdown;
    }

    private function scoreByKeywords(string $text, array &$matched): int
    {
        $score = 0;

        $matched['value'] = $this->findMatches($text, self::VALUE_WORDS);
        if ($matched['value'] !== []) {
            $score += 20;
        }

        $matched['rare_era'] = $this->findMatches($text, self::RARE_ERA_WORDS);
        if ($matched['rare_era'] !== []) {
            $score += 20;
        }

        $matched['quantity'] = $this->findMatches($text, self::QUANTITY_WORDS);
        if ($matched['quantity'] !== []) {
            $score += 10;
        }

        $matched['unsure'] = $this->findMatches($text, self::UNSURE_WORDS);
        if ($matched['unsure'] !== []) {
            $score += 20;
        }

        return $score;
    }

    private function scoreByMetal(?string $metal): int
    {
        if ($metal === null) {
            return 0;
        }

        $lower = mb_strtolower($metal);

        if (str_contains($lower, 'золото') || str_contains($lower, 'gold')) {
            return 25;
        }
        if (str_contains($lower, 'срібло') || str_contains($lower, 'серебро') || str_contains($lower, 'silver')) {
            return 15;
        }
        if (str_contains($lower, 'платина') || str_contains($lower, 'platinum')) {
            return 25;
        }

        return 0;
    }

    /**
     * Аукционная специфика: 0 ставок + watchers > 0 = подозрительно тихо,
     * либо просто свежий лот. >15 ставок = рынок уже сформировал цену, маржи не будет.
     */
    private function scoreByBids(int $bidsCount, Auction $auction): int
    {
        // Уже много ставок — цена близка к рыночной, маржа маленькая
        if ($bidsCount > 20) {
            return -25;
        }
        if ($bidsCount > 10) {
            return -10;
        }
        // 0 ставок ближе к концу — потенциальная находка
        if ($bidsCount === 0 && $auction->ends_at !== null && $auction->ends_at->isFuture()) {
            $minutesLeft = now()->diffInMinutes($auction->ends_at, false);
            if ($minutesLeft <= 60) {
                return 15;
            }
            if ($minutesLeft <= 240) {
                return 5;
            }
        }

        return 0;
    }

    private function scoreByWatchers(int $watchersCount, int $bidsCount): int
    {
        // Много смотрят но не ставят — подозрительно (что-то не так с лотом)
        if ($watchersCount >= 30 && $bidsCount === 0) {
            return -15;
        }
        // Здоровый интерес
        if ($watchersCount >= 10 && $bidsCount < 5) {
            return 5;
        }

        return 0;
    }

    private function scoreBySeller(Auction $auction): int
    {
        $seller = $auction->seller;

        if ($seller === null) {
            // Нет инфы — нейтрально
            return 0;
        }

        $score = 0;

        $rating = (float) ($seller->rating ?? 0);
        if ($rating >= 200) {
            $score += 10;  // опытный
        } elseif ($rating >= 50) {
            $score += 5;
        } elseif ($rating < 5 && $rating > 0) {
            $score -= 15; // новичок
        } elseif ($rating === 0.0) {
            $score -= 10; // нет истории
        }

        // Средний историчский score этого продавца низкий — плохой знак
        if ($seller->analyzed_count >= 5 && $seller->avg_base_score !== null && $seller->avg_base_score < 30) {
            $score -= 10;
        }

        return $score;
    }

    private function findMatches(string $text, array $words): array
    {
        $matches = [];
        foreach ($words as $word) {
            if (mb_strpos($text, $word) !== false) {
                $matches[] = $word;
            }
        }
        return $matches;
    }
}
