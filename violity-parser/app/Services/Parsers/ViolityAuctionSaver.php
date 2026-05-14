<?php

namespace App\Services\Parsers;

use App\Models\Auction;
use App\Models\Seller;
use Illuminate\Support\Carbon;

class ViolityAuctionSaver
{
    /**
     * @param LotPreview[] $previews
     * @return array{seen: int, created: int, updated: int, active: int, ended: int}
     */
    public function saveListing(array $previews, ?int $limit = null): array
    {
        $stats = ['seen' => 0, 'created' => 0, 'updated' => 0, 'active' => 0, 'ended' => 0];

        $sliced = $limit !== null ? array_slice($previews, 0, $limit) : $previews;

        foreach ($sliced as $preview) {
            $stats['seen']++;

            $endsAt = Carbon::instance($preview->endsAt);
            $status = $endsAt->isPast() ? Auction::STATUS_ENDED : Auction::STATUS_ACTIVE;
            $stats[$status === Auction::STATUS_ENDED ? 'ended' : 'active']++;

            $this->touchSeller($preview);

            $existed = Auction::where('lot_id', $preview->lotId)->exists();

            Auction::updateOrCreate(
                ['lot_id' => $preview->lotId],
                [
                    'title' => $preview->title,
                    'url' => $preview->url,
                    'slug' => $preview->slug,
                    'current_bid' => $preview->currentBid,
                    'bids_count' => $preview->bidsCount,
                    'watchers_count' => $preview->watchersCount,
                    'is_buy_now' => $preview->isBuyNow,
                    'is_marketplace' => $preview->isMarketplace,
                    'has_video' => $preview->hasVideo,
                    'is_new' => $preview->isNew,
                    'seller_id' => $preview->sellerId,
                    'seller_nick' => $preview->sellerNick,
                    'image_url' => $preview->imageUrl,
                    'ends_at' => $endsAt,
                    'created_at_violity' => $preview->createdAtViolity
                        ? Carbon::instance($preview->createdAtViolity)
                        : null,
                    'last_seen_at' => now(),
                    'status' => $status,
                ],
            );

            $existed ? $stats['updated']++ : $stats['created']++;
        }

        return $stats;
    }

    public function saveDetails(LotDetails $details): ?Auction
    {
        $auction = Auction::where('lot_id', $details->lotId)->first();
        if ($auction === null) {
            return null;
        }

        $auction->fill([
            'current_bid' => $details->currentBid > 0 ? $details->currentBid : $auction->current_bid,
            'bids_count' => $details->bidsCount,
            'watchers_count' => $details->watchersCount ?? $auction->watchers_count,
            'bid_step' => $details->bidStep,
            'e_material' => $details->material,
            'e_condition' => $details->condition,
            'e_restoration' => $details->restoration,
            'e_defects' => $details->defects,
            'e_location' => $details->location,
            'e_payment' => $details->payment,
            'e_delivery' => $details->delivery,
            'e_description' => $details->description,
            'metal_caption' => $details->metalCaption,
            'image_url' => $details->mainImageUrl ?? $auction->image_url,
            'photo_count' => $details->photoCount,
            'last_lot_fetch_at' => now(),
        ]);

        $rawData = (array) ($auction->raw_data ?? []);
        $rawData['photos'] = $details->photos;
        $rawData['max_autobid'] = $details->maxAutobid;
        $rawData['title_from_lot'] = $details->title;
        $auction->raw_data = $rawData;

        if ($details->createdAtViolity !== null) {
            $auction->created_at_violity = Carbon::instance($details->createdAtViolity);
        }
        if ($details->sellerNick !== null) {
            $auction->seller_nick = $details->sellerNick;
        }

        $auction->save();

        if ($details->sellerId !== null && $details->sellerRating !== null) {
            Seller::where('seller_id', $details->sellerId)->update([
                'rating' => $details->sellerRating,
            ]);
        }

        return $auction;
    }

    private function touchSeller(LotPreview $preview): void
    {
        if ($preview->sellerId === null) {
            return;
        }

        $seller = Seller::firstOrNew(
            ['seller_id' => $preview->sellerId],
            ['first_seen_at' => now()],
        );

        $seller->nick = $preview->sellerNick ?? $seller->nick ?? '';
        $seller->last_seen_at = now();

        if (!$seller->exists) {
            $seller->lots_seen_count = 1;
            $seller->save();
        } else {
            $seller->save();
            $seller->increment('lots_seen_count');
        }
    }
}
