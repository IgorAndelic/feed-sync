<?php

declare(strict_types=1);

namespace FeedSync;

/**
 * All SQL lives here. Every value is bound, never concatenated.
 */
final readonly class ListingStore
{
    private const CHUNK_SIZE = 500;

    public function __construct(private \PDO $pdo)
    {
    }

    public function find(string $source, string $externalId): ?StoredListing
    {
        $row = $this->run(
            'SELECT status, content_hash FROM listings WHERE source = ? AND external_id = ?',
            [$source, $externalId],
        )->fetch(\PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        return new StoredListing(
            ListingStatus::from((string) $row['status']),
            (string) $row['content_hash'],
        );
    }

    public function insert(string $source, FeedItem $item): void
    {
        $this->run(
            'INSERT INTO listings (title, price_cents, url, status, content_hash, source, external_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            $this->values($source, $item, ListingStatus::Active),
        );
    }

    public function update(string $source, FeedItem $item, ListingStatus $status): void
    {
        $this->run(
            'UPDATE listings
             SET title = ?, price_cents = ?, url = ?, status = ?, content_hash = ?
             WHERE source = ? AND external_id = ?',
            $this->values($source, $item, $status),
        );
    }

    /** @return list<string> */
    public function activeIds(string $source): array
    {
        $ids = $this->run(
            'SELECT external_id FROM listings WHERE source = ? AND status = ? ORDER BY external_id',
            [$source, ListingStatus::Active->value],
        )->fetchAll(\PDO::FETCH_COLUMN);

        return array_map(strval(...), array_values($ids));
    }

    /**
     * All or nothing. The status condition protects a listing that was sold
     * after activeIds() had been read.
     *
     * @param list<string> $externalIds
     */
    public function deactivate(string $source, array $externalIds): int
    {
        $deactivated = 0;
        $this->pdo->beginTransaction();

        try {
            foreach (array_chunk($externalIds, self::CHUNK_SIZE) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));

                $deactivated += $this->run(
                    "UPDATE listings SET status = ?
                     WHERE source = ? AND status = ? AND external_id IN ({$placeholders})",
                    [ListingStatus::Inactive->value, $source, ListingStatus::Active->value, ...$chunk],
                )->rowCount();
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();

            throw $e;
        }

        return $deactivated;
    }

    /** @return list<string|int|null> */
    private function values(string $source, FeedItem $item, ListingStatus $status): array
    {
        return [
            $item->title,
            $item->priceCents,
            $item->url,
            $status->value,
            $item->contentHash(),
            $source,
            $item->externalId,
        ];
    }

    /** @param list<string|int|null> $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement;
    }
}
