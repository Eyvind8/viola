<?php

namespace App\Services\Parsers;

use DateTimeImmutable;

final class LotDetails
{
    public function __construct(
        public readonly int $lotId,
        public readonly string $title,
        public readonly int $currentBid,
        public readonly int $bidsCount,
        public readonly ?int $watchersCount,
        public readonly ?int $bidStep,
        public readonly ?int $maxAutobid,
        public readonly ?DateTimeImmutable $createdAtViolity,
        public readonly ?int $sellerId,
        public readonly ?string $sellerNick,
        public readonly ?float $sellerRating,
        public readonly ?string $material,
        public readonly ?string $condition,
        public readonly ?string $restoration,
        public readonly ?string $defects,
        public readonly ?string $location,
        public readonly ?string $payment,
        public readonly ?string $delivery,
        public readonly ?string $description,
        public readonly ?string $metalCaption,
        public readonly ?string $mainImageUrl,
        public readonly int $photoCount,
        /** @var string[] */
        public readonly array $photos,
    ) {}
}
