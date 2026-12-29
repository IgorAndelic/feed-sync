<?php

declare(strict_types=1);

namespace FeedSync;

final readonly class StoredListing
{
    public function __construct(
        public ListingStatus $status,
        public string $contentHash,
    ) {
    }
}
