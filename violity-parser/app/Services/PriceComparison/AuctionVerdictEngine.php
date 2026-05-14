<?php

namespace App\Services\PriceComparison;

use App\Contracts\ExchangeRateInterface;
use App\Enums\Verdict;
use App\Models\Auction;
use App\Services\Analyzers\AuctionScorer;
use Illuminate\Support\Facades\Log;

/**
 * Принимает Auction (уже с детализацией со страницы лота), оценивает:
 *   1. heuristic score через AuctionScorer
 *   2. рыночную цену через NumistaFetcher (melt × коллекторский множитель)
 *   3. margin от current_bid
 *   4. risk score (специфика аукциона)
 *   5. итоговый verdict
 */
class AuctionVerdictEngine
{
    /**
     * Verdict пороги (margin% и max risk).
     */
    private const THRESHOLDS = [
        // [verdict, min_margin, max_risk]
        [Verdict::Platinum, 400.0, 40],
        [Verdict::Good,     200.0, 60],
        [Verdict::Ok,       100.0, 80],
    ];

    public function __construct(
        private readonly AuctionScorer $scorer,
        private readonly NumistaFetcher $numista,
        private readonly ExchangeRateInterface $exchange,
    ) {}

    /**
     * @return array{
     *   verdict: Verdict,
     *   base_score: int,
     *   score_breakdown: array,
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

        // Early exit по скорингу — сразу SKIP
        if ($scoreBreakdown['early_exit'] !== null) {
            return $this->buildResult(
                verdict: Verdict::Skip,
                baseScore: $baseScore,
                scoreBreakdown: $scoreBreakdown,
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
                marketPriceUah: null,
                margin: null,
                profit: null,
                risk: 80,
                priceComparison: ['skipped' => 'base_score_low'],
            );
        }

        // Numista: пытаемся найти monetку
        $query = $this->buildNumistaQuery($auction);
        $prices = $this->numista->search($query);

        if ($prices === []) {
            return $this->buildResult(
                verdict: Verdict::Unknown,
                baseScore: $baseScore,
                scoreBreakdown: $scoreBreakdown,
                marketPriceUah: null,
                margin: null,
                profit: null,
                risk: 50,
                priceComparison: ['numista_query' => $query, 'matches' => []],
            );
        }

        // Берём медианную из найденных (между min и max)
        $usdPrices = array_column($prices, 'price_usd');
        sort($usdPrices);
        $median = $usdPrices[(int) floor(count($usdPrices) / 2)];
        $marketUah = $this->exchange->convert($median, 'USD', 'UAH');

        $currentBid = (int) $auction->current_bid;
        if ($currentBid === 0) {
            return $this->buildResult(
                verdict: Verdict::Unknown,
                baseScore: $baseScore,
                scoreBreakdown: $scoreBreakdown,
                marketPriceUah: $marketUah,
                margin: null,
                profit: null,
                risk: 50,
                priceComparison: ['numista_query' => $query, 'matches' => $prices, 'reason' => 'no_current_bid'],
            );
        }

        $margin = (($marketUah - $currentBid) / $marketUah) * 100.0;
        $profit = $marketUah - $currentBid;
        $risk = $this->calcRiskScore($auction, $margin, $scoreBreakdown);

        $verdict = $this->determineVerdict($margin, $risk);

        return $this->buildResult(
            verdict: $verdict,
            baseScore: $baseScore,
            scoreBreakdown: $scoreBreakdown,
            marketPriceUah: round($marketUah, 2),
            margin: round($margin, 2),
            profit: round($profit, 2),
            risk: $risk,
            priceComparison: [
                'numista_query' => $query,
                'matches' => $prices,
                'median_usd' => $median,
                'usd_uah_rate' => round($this->exchange->convert(1.0, 'USD', 'UAH'), 4),
            ],
        );
    }

    /**
     * Numista ищет по английскому → транслируем украинские/русские нумизматические термины.
     */
    private const QUERY_TRANSLATIONS = [
        '/\bрубл[еяьії]+в?\b/iu' => 'ruble',
        '/\bкопійк[аиу]?\b/iu' => 'kopek',
        '/\bкопе[йє]к[аиу]?\b/iu' => 'kopek',
        '/\bкарбован(ец|ця|ців|ці)?\b/iu' => 'karbovanets',
        '/\bгривн[яіі]\b/iu' => 'hryvnia',
        '/\bпен(с|сі)\b/iu' => 'pence',
        '/\bдолар(а|ів)?\b/iu' => 'dollar',
        '/\bцент(а|ів)?\b/iu' => 'cent',
        '/\bталер\b/iu' => 'thaler',
        '/\bРос(сія|ійська|сия|ійський)?\b/iu' => 'Russia',
        '/\bСРСР|СССР\b/iu' => 'USSR',
        '/\bУкраїн[аи]\b/iu' => 'Ukraine',
        '/\bАнгл[іи][ияія]\b/iu' => 'England',
        '/\bВеликобритан[іи][яії]\b/iu' => 'Britain',
        '/\bкорол(ев|іви|еви)\b/iu' => 'queen',
        '/\bроку?\b/iu' => '',
        '/\bр\.\b/iu' => '',
        '/\bг\.\b/iu' => '',
    ];

    private const METAL_TRANSLATIONS = [
        'золото' => 'gold',
        'срібло' => 'silver',
        'серебро' => 'silver',
        'мідь' => 'copper',
        'медь' => 'copper',
        'бронза' => 'bronze',
        'платина' => 'platinum',
        'нікель' => 'nickel',
        'никель' => 'nickel',
    ];

    private function buildNumistaQuery(Auction $auction): string
    {
        $title = preg_replace(
            array_keys(self::QUERY_TRANSLATIONS),
            array_values(self::QUERY_TRANSLATIONS),
            (string) $auction->title,
        );

        $parts = [$title];

        if ($auction->metal_caption !== null) {
            $metalLower = mb_strtolower($auction->metal_caption);
            foreach (self::METAL_TRANSLATIONS as $ua => $en) {
                if (str_contains($metalLower, $ua)) {
                    $parts[] = $en;
                    break;
                }
            }
        }

        return trim(preg_replace('/\s+/u', ' ', implode(' ', array_filter($parts))));
    }

    private function calcRiskScore(Auction $auction, float $margin, array $scoreBreakdown): int
    {
        $risk = 0;

        // Слишком хороший margin — подозрительно
        if ($margin > 500) {
            $risk += 25;
        } elseif ($margin > 300) {
            $risk += 15;
        }

        // Низкое качество описания
        $descLen = mb_strlen($auction->e_description ?? '');
        if ($descLen < 30) {
            $risk += 20;
        }

        // Мало фото — скрывают дефекты
        if ($auction->photo_count < 3) {
            $risk += 15;
        }

        // Продавец
        $seller = $auction->seller;
        $rating = $seller?->rating ?? 0;
        if ($rating < 5 && $rating > 0) {
            $risk += 20;
        } elseif ($rating === 0.0) {
            $risk += 25;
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
            'market_price_uah' => $marketPriceUah,
            'margin_percent' => $margin,
            'profit_uah' => $profit,
            'risk_score' => $risk,
            'price_comparison' => $priceComparison,
        ];
    }
}
