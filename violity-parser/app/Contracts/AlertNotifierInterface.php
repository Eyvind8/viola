<?php

namespace App\Contracts;

use App\Models\Auction;
use App\Models\AuctionAnalysis;

interface AlertNotifierInterface
{
    public function notify(Auction $auction, AuctionAnalysis $analysis): bool;
}
