<?php

declare(strict_types=1);

namespace FeedSync;

/**
 * One validated row of a partner feed.
 */
final readonly class FeedItem
{
    private function __construct(
        public string $externalId,
        public string $title,
        public ?int $priceCents,
        public string $url,
    ) {
    }

    /**
     * @param array<mixed> $row
     *
     * @throws InvalidFeedItem
     */
    public static function fromRow(string $externalId, array $row): self
    {
        return new self(
            $externalId,
            self::text($row, 'title'),
            self::priceCents($row['price'] ?? null),
            self::text($row, 'url'),
        );
    }

    /**
     * Changes only when something we store has changed.
     */
    public function contentHash(): string
    {
        return hash('sha256', json_encode(
            [$this->title, $this->priceCents, $this->url],
            \JSON_THROW_ON_ERROR,
        ));
    }

    /** @param array<mixed> $row */
    private static function text(array $row, string $field): string
    {
        $value = $row[$field] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidFeedItem("Missing {$field}");
        }

        // Partners sometimes send Windows-1250 inside a feed declared as UTF-8
        if (preg_match('//u', $value) !== 1) {
            throw new InvalidFeedItem("Field {$field} is not valid UTF-8");
        }

        return trim($value);
    }

    /**
     * A missing price is allowed ("price on request"), a broken one is not.
     */
    private static function priceCents(mixed $price): ?int
    {
        if ($price === null || $price === '') {
            return null;
        }

        if (!is_numeric($price) || $price < 0) {
            throw new InvalidFeedItem('Invalid price');
        }

        return (int) round((float) $price * 100);
    }
}
