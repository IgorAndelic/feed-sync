<?php

declare(strict_types=1);

namespace FeedSync\Tests;

use FeedSync\FeedSync;
use FeedSync\ListingStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real database: SQLite by default, MariaDB in CI.
 */
final class FeedSyncTest extends TestCase
{
    private \PDO $pdo;
    private FeedSync $sync;

    protected function setUp(): void
    {
        $this->pdo = new \PDO(
            getenv('TEST_DSN') ?: 'sqlite::memory:',
            getenv('TEST_DB_USER') ?: null,
            getenv('TEST_DB_PASSWORD') ?: null,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $this->pdo->exec('DROP TABLE IF EXISTS listings');
        $this->pdo->exec((string) file_get_contents(__DIR__.'/../schema.sql'));

        $this->sync = new FeedSync(new ListingStore($this->pdo));
    }

    #[Test]
    public function createsUpdatesAndLeavesUnchangedListingsAlone(): void
    {
        $this->sync->sync('partner', [self::row('a'), self::row('b')]);

        $result = $this->sync->sync('partner', [
            self::row('a'),
            self::row('b', ['price' => '19.99']),
            self::row('c'),
        ]);

        self::assertSame([1, 1, 1], [$result->created, $result->updated, $result->unchanged]);
        self::assertSame(1999, (int) $this->column('b', 'price_cents'));
        self::assertSame([], $result->errors);
    }

    #[Test]
    public function deactivatesListingsThatLeftTheFeed(): void
    {
        $this->sync->sync('partner', self::rows(10));

        $result = $this->sync->sync('partner', self::rows(8));

        self::assertSame(2, $result->deactivated);
        self::assertSame('inactive', $this->column('10', 'status'));
        self::assertSame('active', $this->column('8', 'status'));
    }

    #[Test]
    public function emptyFeedDoesNotWipeTheCatalogue(): void
    {
        $this->sync->sync('partner', self::rows(10));

        $result = $this->sync->sync('partner', []);

        self::assertSame(0, $result->deactivated);
        self::assertStringContainsString('10 of 10', (string) $result->deactivationSkipped);
        self::assertSame(10, $this->countActive('partner'));
    }

    #[Test]
    public function limitIsInclusive(): void
    {
        $this->sync->sync('partner', self::rows(10));

        self::assertSame(3, $this->sync->sync('partner', self::rows(7))->deactivated, '30% is allowed.');

        $result = $this->sync->sync('partner', self::rows(4));

        self::assertSame(0, $result->deactivated, '3 of 7 is above 30%.');
        self::assertNotNull($result->deactivationSkipped);
    }

    #[Test]
    public function forceOverridesTheLimit(): void
    {
        $this->sync->sync('partner', self::rows(10));

        $result = $this->sync->sync('partner', self::rows(1), force: true);

        self::assertSame(9, $result->deactivated);
        self::assertNull($result->deactivationSkipped);
    }

    #[Test]
    public function soldListingStaysSoldWhileStillInTheFeed(): void
    {
        $this->sync->sync('partner', [self::row('a')]);
        $this->setStatus('a', 'sold');

        $this->sync->sync('partner', [self::row('a', ['price' => 5])]);

        self::assertSame('sold', $this->column('a', 'status'));
        self::assertSame(500, (int) $this->column('a', 'price_cents'));
    }

    #[Test]
    public function returningListingIsReactivatedEvenIfUnchanged(): void
    {
        $this->sync->sync('partner', [self::row('a')]);
        $this->setStatus('a', 'inactive');

        $result = $this->sync->sync('partner', [self::row('a')]);

        self::assertSame(1, $result->updated);
        self::assertSame('active', $this->column('a', 'status'));
    }

    /** @param array<string, mixed> $broken */
    #[Test]
    #[DataProvider('brokenFields')]
    public function brokenRowFailsAloneAndKeepsItsListingActive(array $broken, string $error): void
    {
        $this->sync->sync('partner', self::rows(3));

        $result = $this->sync->sync('partner', [
            self::row('1'),
            self::row('2', $broken),
            self::row('3', ['title' => 'New title']),
        ]);

        self::assertCount(1, $result->errors);
        self::assertStringStartsWith('Item 2:', $result->errors[0]);
        self::assertStringContainsString($error, $result->errors[0]);
        self::assertSame('New title', $this->column('3', 'title'), 'Later rows are still processed.');
        self::assertSame('Listing 2', $this->column('2', 'title'), 'Old data is kept.');
        self::assertSame(3, $this->countActive('partner'));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function brokenFields(): iterable
    {
        yield 'missing title' => [['title' => null], 'Missing title'];
        yield 'blank url' => [['url' => ' '], 'Missing url'];
        yield 'price is text' => [['price' => 'call us'], 'Invalid price'];
        yield 'negative price' => [['price' => -1], 'Invalid price'];
        yield 'windows-1250 text' => [['title' => "Ku\xE6a"], 'not valid UTF-8'];
        yield 'rejected by the database' => [['title' => str_repeat('x', 300)], 'SQLSTATE'];
    }

    #[Test]
    public function rowWithoutIdBlocksDeactivation(): void
    {
        $this->sync->sync('partner', self::rows(10));

        $result = $this->sync->sync('partner', [...self::rows(9), ['title' => 'Which one is this?']]);

        self::assertCount(1, $result->errors);
        self::assertSame(0, $result->deactivated);
        self::assertStringContainsString('without an id', (string) $result->deactivationSkipped);
    }

    #[Test]
    public function firstOfDuplicateRowsWins(): void
    {
        $result = $this->sync->sync('partner', [
            self::row('a', ['title' => 'First']),
            self::row('a', ['title' => 'Second']),
        ]);

        self::assertSame(1, $result->created);
        self::assertSame('First', $this->column('a', 'title'));
    }

    #[Test]
    public function partnersDoNotAffectEachOther(): void
    {
        $this->sync->sync('partner', self::rows(3));
        $this->sync->sync('other', self::rows(3));

        $this->sync->sync('partner', [], force: true);

        self::assertSame(0, $this->countActive('partner'));
        self::assertSame(3, $this->countActive('other'));
    }

    #[Test]
    public function deactivatesMoreListingsThanFitInOneQuery(): void
    {
        $this->sync->sync('partner', self::rows(1201));

        $result = $this->sync->sync('partner', [self::row('1')], force: true);

        self::assertSame(1200, $result->deactivated);
        self::assertSame(1, $this->countActive('partner'));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function row(string $id, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id,
            'title' => "Listing {$id}",
            'price' => 100,
            'url' => "https://example.com/{$id}",
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function rows(int $count): array
    {
        return array_map(static fn (int $id): array => self::row((string) $id), range(1, $count));
    }

    private function setStatus(string $id, string $status): void
    {
        $this->pdo->prepare('UPDATE listings SET status = ? WHERE external_id = ?')->execute([$status, $id]);
    }

    private function column(string $id, string $column): mixed
    {
        $statement = $this->pdo->prepare("SELECT {$column} FROM listings WHERE external_id = ?");
        $statement->execute([$id]);

        return $statement->fetchColumn();
    }

    private function countActive(string $source): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM listings WHERE source = ? AND status = 'active'");
        $statement->execute([$source]);

        return (int) $statement->fetchColumn();
    }
}
