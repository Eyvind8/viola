<?php

namespace App\Contracts;

interface PriceFetcherInterface
{
    public function search(string $query, ?int $analysisId = null): array;

    public function platform(): string;
}
