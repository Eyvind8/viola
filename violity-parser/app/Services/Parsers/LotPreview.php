<?php

namespace App\Services\Parsers;

use DateTimeImmutable;

final class LotPreview
{
    public function __construct(
        public readonly int $lotId,
        public readonly string $title,
        public readonly string $url,
        public readonly ?string $slug,
        public readonly int $currentBid,
        public readonly int $bidsCount,
        public readonly int $watchersCount,
        public readonly bool $isBuyNow,
        public readonly bool $isMarketplace,
        public readonly bool $hasVideo,
        public readonly bool $isNew,
        public readonly bool $isNoCounters,
        public readonly ?int $sellerId,
        public readonly ?string $sellerNick,
        public readonly ?string $imageUrl,
        public readonly DateTimeImmutable $endsAt,
        public readonly ?DateTimeImmutable $createdAtViolity,
    ) {}
}
