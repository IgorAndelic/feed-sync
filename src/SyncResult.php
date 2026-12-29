<?php

declare(strict_types=1);

namespace FeedSync;

final class SyncResult
{
    public int $created = 0;
    public int $updated = 0;
    public int $unchanged = 0;
    public int $deactivated = 0;

    /** Why missing listings were left active, or null if nothing was held back. */
    public ?string $deactivationSkipped = null;

    /** @var list<string> */
    public array $errors = [];
}
