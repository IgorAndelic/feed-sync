<?php

declare(strict_types=1);

namespace FeedSync;

/**
 * Makes our listings match a partner feed, assuming the feed will sometimes
 * be broken, incomplete or empty.
 */
final readonly class FeedSync
{
    public function __construct(
        private ListingStore $store,
        private int $maxDeactivationPercent = 30,
    ) {
    }

    /**
     * @param iterable<mixed> $rows  the complete feed, one decoded row at a time
     * @param bool            $force deactivate missing listings even above the limit
     */
    public function sync(string $source, iterable $rows, bool $force = false): SyncResult
    {
        $result = new SyncResult();
        $seen = [];
        $hasRowWithoutId = false;

        foreach ($rows as $position => $row) {
            $externalId = $this->externalId($row);

            if (!is_array($row) || $externalId === null) {
                $hasRowWithoutId = true;
                $result->errors[] = "Row {$position}: missing id";
                continue;
            }

            if (isset($seen[$externalId])) {
                continue;
            }

            // Marked before validation: a row we cannot read is still in the
            // feed, so its listing must not be treated as missing.
            $seen[$externalId] = true;

            try {
                $this->save($source, FeedItem::fromRow($externalId, $row), $result);
            } catch (InvalidFeedItem|\PDOException $e) {
                $result->errors[] = "Item {$externalId}: {$e->getMessage()}";
            }
        }

        $this->deactivateMissing($source, $seen, $hasRowWithoutId, $force, $result);

        return $result;
    }

    private function save(string $source, FeedItem $item, SyncResult $result): void
    {
        $stored = $this->store->find($source, $item->externalId);

        if ($stored === null) {
            $this->store->insert($source, $item);
            ++$result->created;

            return;
        }

        // The partner's feed can lag behind a sale, so it never reopens one.
        $status = $stored->status === ListingStatus::Sold ? ListingStatus::Sold : ListingStatus::Active;

        if ($stored->status === $status && $stored->contentHash === $item->contentHash()) {
            ++$result->unchanged;

            return;
        }

        $this->store->update($source, $item, $status);
        ++$result->updated;
    }

    /** @param array<array-key, true> $seen */
    private function deactivateMissing(
        string $source,
        array $seen,
        bool $hasRowWithoutId,
        bool $force,
        SyncResult $result,
    ): void {
        $active = $this->store->activeIds($source);
        $missing = array_values(array_filter(
            $active,
            static fn (string $id): bool => !isset($seen[$id]),
        ));

        if ($missing === []) {
            return;
        }

        if (!$force && $hasRowWithoutId) {
            $result->deactivationSkipped = 'The feed has rows without an id, so we cannot tell what is missing.';

            return;
        }

        $percent = count($missing) / count($active) * 100;

        if (!$force && $percent > $this->maxDeactivationPercent) {
            $result->deactivationSkipped = sprintf(
                '%d of %d active listings are missing (%.1f%%, limit %d%%). The feed may be broken.',
                count($missing),
                count($active),
                $percent,
                $this->maxDeactivationPercent,
            );

            return;
        }

        $result->deactivated = $this->store->deactivate($source, $missing);
    }

    private function externalId(mixed $row): ?string
    {
        $id = is_array($row) ? ($row['id'] ?? null) : null;

        if (is_int($id)) {
            return (string) $id;
        }

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }
}
