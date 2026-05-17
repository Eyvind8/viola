<?php

namespace App\Services\PriceComparison;

use App\Contracts\CoinAnalyzerInterface;
use App\Contracts\ExchangeRateInterface;
use App\Enums\Verdict;
use App\Models\Auction;
use App\Services\Analyzers\AuctionScorer;

/**
 * Принимает Auction (с детализацией со страницы лота), оценивает:
 *   1. heuristic score через AuctionScorer
 *   2. AI-аналитик (Claude/Gemini) → estimated_market_price_uah как primary
 *   3. NumistaFetcher используется только как sanity-check для драгметаллов
 *      (если AI цена сильно ниже melt value — подозрение, +risk)
 *   4. margin от current_bid
 *   5. risk score (специфика аукциона + AI authenticity_risk)
 *   6. verdict по таблице
 */
class AuctionVerdictEngine
{
    /**
     * Verdict пороги (margin% и max risk).
     */
    private const THRESHOLDS = [
        [Verdict::Platinum, 400.0, 40],
        [Verdict::Good,     200.0, 60],
        [Verdict::Ok,       100.0, 80],
    ];

    public function __construct(
        private readonly AuctionScorer $scorer,
        private readonly CoinAnalyzerInterface $ai,
        private readonly NumistaFetcher $numista,
        private readonly ExchangeRateInterface $exchange,
    ) {}

    /**
     * @return array{
     *   verdict: Verdict,
     *   base_score: int,
     *   score_breakdown: array,
     *   ai_analysis: ?array,
     *   market_price_uah: ?float,
     *   margin_percent: ?float,
     *   profit_uah: ?float,
     *   risk_score: int,
     *   price_comparison: array,
     * }
     */
    public function evaluate(Auction $auction): array
    {
        $scoreBreakdown = $this->scorer->scoreDetailed($auction);
        $baseScore = $scoreBreakdown['total'];

        // Early exit по скорингу — сразу SKIP, AI не зовём (экономия токенов)
        if ($scoreBreakdown['early_exit'] !== null) {
            return $this->buildResult(
                verdict: Verdict::Skip,
                baseScore: $baseScore,
                scoreBreakdown: $scoreBreakdown,
                aiAnalysis: null,
                marketPriceUah: null,
                margin: null,
                profit: null,
                risk: 100,
                priceComparison: ['skipped' => $scoreBreakdown['early_exit']],
            );
        }

        if ($baseScore < AuctionScorer::MIN_SCORE) {
            return $this->buildResult(
                verdict: Verdict::Skip,
                baseScore: $baseScore,
                scoreBreakdown: $scoreBreakdown,
                aiAnalysis: null,
                marketPriceUah: null,
                margin: null,
                profit: null,
                risk: 80,
                priceComparison: ['skipped' => 'base_score_low'],
            );
        }

        // Главный источник — AI
        $aiResult = $this->ai->analyze($auction);
        $marketUah = (float) ($aiResult['estimated_market_price_uah'] ?? 0);
        $currentBid = (int) $auction->current_bid;

        if ($marketUah <= 0 || $currentBid === 0) {
            return $this->buildResult(
                verdict: Verdict::Unknown,
                baseScore: $baseScore,
                scoreBreakdown: $scoreBreakdown,
                aiAnalysis: $aiResult,
                marketPriceUah: null,
                margin: null,
                profit: null,
                risk: 60,
                priceComparison: [
                    'source' => 'ai',
                    'reason' => $marketUah <= 0 ? 'ai_market_zero' : 'no_current_bid',
                ],
            );
        }

        $margin = (($marketUah - $currentBid) / $marketUah) * 100.0;
        $profit = $marketUah - $currentBid;

        // Sanity check: для драгметаллов сравниваем AI-цену с melt value.
        // Если AI цена < melt — это подозрительно (либо AI занизил, либо лот странный).
        $sanityRiskBoost = 0;
        $sanityInfo = null;
        if ($this->isPreciousMetal($auction, $aiResult)) {
            $sanityInfo = $this->meltSanityCheck($auction, $aiResult, $marketUah);
            $sanityRiskBoost = $sanityInfo['risk_boost'] ?? 0;
        }

        $risk = $this->calcRiskScore($auction, $margin, $aiResult) + $sanityRiskBoost;
        $risk = min(max($risk, 0), 100);

        $verdict = $this->determineVerdict($margin, $risk);

        return $this->buildResult(
            verdict: $verdict,
            baseScore: $baseScore,
            scoreBreakdown: $scoreBreakdown,
            aiAnalysis: $aiResult,
            marketPriceUah: round($marketUah, 2),
            margin: round($margin, 2),
            profit: round($profit, 2),
            risk: $risk,
            priceComparison: [
                'source' => 'ai',
                'provider' => $aiResult['provider'] ?? 'unknown',
                'ai_market_uah' => $marketUah,
                'ai_western_usd' => $aiResult['estimated_western_price_usd'] ?? 0,
                'sanity' => $sanityInfo,
            ],
        );
    }

    private function isPreciousMetal(Auction $auction, array $aiResult): bool
    {
        $haystack = mb_strtolower(
            ($auction->metal_caption ?? '') . ' '
            . ($aiResult['material'] ?? '') . ' '
            . ($aiResult['coin_type'] ?? ''),
        );

        return str_contains($haystack, 'золото') || str_contains($haystack, 'gold')
            || str_contains($haystack, 'срібло') || str_contains($haystack, 'серебро') || str_contains($haystack, 'silver')
            || str_contains($haystack, 'платина') || str_contains($haystack, 'platinum');
    }

    /**
     * Sanity check: вызываем Numista (если есть key), сравниваем melt с AI-ценой.
     * Возвращает ['risk_boost' => int, 'note' => string, 'melt_uah' => ?float]
     */
    private function meltSanityCheck(Auction $auction, array $aiResult, float $aiMarketUah): array
    {
        $query = trim(
            ($aiResult['search_query_ebay'] ?? '')
            ?: ($auction->title . ' ' . ($auction->metal_caption ?? ''))
        );

        $prices = $this->numista->search($query);
        if ($prices === []) {
            return ['risk_boost' => 0, 'note' => 'no_numista_match', 'melt_uah' => null];
        }

        $usd = array_column($prices, 'price_usd');
        sort($usd);
        $median = (float) $usd[(int) floor(count($usd) / 2)];
        $meltUah = $this->exchange->convert($median, 'USD', 'UAH');

        // AI занизил цену драгметалла ниже его melt → подозрение
        if ($aiMarketUah > 0 && $aiMarketUah < $meltUah * 0.7) {
            return [
                'risk_boost' => 25,
                'note' => 'ai_below_melt',
                'melt_uah' => round($meltUah, 2),
            ];
        }

        return [
            'risk_boost' => 0,
            'note' => 'ok',
            'melt_uah' => round($meltUah, 2),
        ];
    }

    private function calcRiskScore(Auction $auction, float $margin, array $aiResult): int
    {
        $risk = 0;

        // Слишком хороший margin — подозрительно
        if ($margin > 500) {
            $risk += 25;
        } elseif ($margin > 300) {
            $risk += 15;
        }

        // AI authenticity_risk
        $auth = strtoupper((string) ($aiResult['authenticity_risk'] ?? 'MEDIUM'));
        $risk += match ($auth) {
            'HIGH' => 35,
            'MEDIUM' => 10,
            'LOW' => 0,
            default => 10,
        };

        // AI description_quality
        $dq = strtoupper((string) ($aiResult['description_quality'] ?? 'MEDIUM'));
        if ($dq === 'LOW') {
            $risk += 10;
        }

        // Низкое качество описания (длина)
        $descLen = mb_strlen($auction->e_description ?? '');
        if ($descLen < 30) {
            $risk += 10;
        }

        // Мало фото
        if ($auction->photo_count < 3) {
            $risk += 10;
        }

        // Продавец
        $rating = $auction->seller?->rating ?? 0;
        if ($rating < 5 && $rating > 0) {
            $risk += 15;
        } elseif ($rating === 0.0) {
            $risk += 20;
        }

        // Подозрительно тихо: 0 ставок + watchers > 20 + час до конца
        if (
            $auction->bids_count === 0
            && $auction->watchers_count > 20
            && $auction->ends_at !== null
            && now()->diffInMinutes($auction->ends_at, false) <= 60
        ) {
            $risk += 25;
        }

        return min(max($risk, 0), 100);
    }

    private function determineVerdict(float $margin, int $risk): Verdict
    {
        foreach (self::THRESHOLDS as [$verdict, $minMargin, $maxRisk]) {
            if ($margin >= $minMargin && $risk <= $maxRisk) {
                return $verdict;
            }
        }

        if ($margin >= 50.0) {
            return Verdict::Pass;
        }

        return Verdict::Skip;
    }

    private function buildResult(
        Verdict $verdict,
        int $baseScore,
        array $scoreBreakdown,
        ?array $aiAnalysis,
        ?float $marketPriceUah,
        ?float $margin,
        ?float $profit,
        int $risk,
        array $priceComparison,
    ): array {
        return [
            'verdict' => $verdict,
            'base_score' => $baseScore,
            'score_breakdown' => $scoreBreakdown,
            'ai_analysis' => $aiAnalysis,
            'market_price_uah' => $marketPriceUah,
            'margin_percent' => $margin,
            'profit_uah' => $profit,
            'risk_score' => $risk,
            'price_comparison' => $priceComparison,
        ];
    }
}
