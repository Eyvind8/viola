<?php

namespace App\Contracts;

interface ExchangeRateInterface
{
    public function convert(float $amount, string $from, string $to): float;

    public function getRate(string $from, string $to): float;
}
