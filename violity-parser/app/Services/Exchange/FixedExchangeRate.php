<?php

namespace App\Services\Exchange;

use App\Contracts\ExchangeRateInterface;

class FixedExchangeRate implements ExchangeRateInterface
{
    private const RATES = [
        'USD_UAH' => 41.5,
        'UAH_USD' => 0.0241,
        'EUR_UAH' => 45.0,
        'UAH_EUR' => 0.0222,
        'EUR_USD' => 1.08,
        'USD_EUR' => 0.926,
    ];

    public function convert(float $amount, string $from, string $to): float
    {
        if ($from === $to) {
            return $amount;
        }

        return $amount * $this->getRate($from, $to);
    }

    public function getRate(string $from, string $to): float
    {
        $key = strtoupper($from) . '_' . strtoupper($to);

        return self::RATES[$key] ?? throw new \InvalidArgumentException(
            "Exchange rate not found: {$key}"
        );
    }
}
