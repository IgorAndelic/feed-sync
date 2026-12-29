<?php

declare(strict_types=1);

namespace FeedSync;

enum ListingStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Sold = 'sold';
}
