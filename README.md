# Feed sync

[![Tests](https://github.com/IgorAndelic/feed-sync/actions/workflows/tests.yml/badge.svg)](https://github.com/IgorAndelic/feed-sync/actions/workflows/tests.yml)

Keeps a listings table in line with a partner's feed. Plain PHP and PDO, no
framework.

The rules come from [tvojioglasi.hr](https://tvojioglasi.hr), a classifieds
platform I built and run, which imports 45 partner feeds a day. The production
version uses Symfony, Doctrine and a Go importer. This is a smaller version of
the same logic that is easy to read and run.

## The problem

Creating and updating listings is the easy part. The risk is in removing them:
"not in the feed" usually means "gone", but sometimes it means the partner's
export broke last night.

| Situation | What happens |
| --- | --- |
| Feed is empty or suddenly much shorter | Nothing is deactivated above a 30% limit, and the result says why |
| One row is broken | It is reported, the rest continue, and its listing stays online |
| A row has no id | Nothing is deactivated, because we cannot tell what is missing |
| Item was sold, but the feed still has it | It stays sold |
| Item comes back | It is active again |
| Nothing changed | No write to the database |

## Usage

```php
$sync = new FeedSync(new ListingStore($pdo));
$result = $sync->sync('partner-name', $rows);

if ($result->deactivationSkipped !== null) {
    // tell a person, who can check the feed and run it again with force: true
}
```

## Run the checks

```bash
composer install
composer test
composer stan
```

Tests use a real database instead of mocks: in-memory SQLite locally, and both
SQLite and MariaDB in CI.

## Limits

- Two syncs of the same partner must not run at the same time. Use a lock in
  the cron job.
- MariaDB's default collation ignores case. If a partner's ids differ only by
  case, give `external_id` a binary collation.
