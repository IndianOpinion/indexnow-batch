<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch\Tests\Integration;

use IndianOpinion\IndexNowBatch\Queue\EnqueueResult;
use IndianOpinion\IndexNowBatch\Queue\QueueRow;
use IndianOpinion\IndexNowBatch\Queue\Schema;
use IndianOpinion\IndexNowBatch\Queue\SchemaException;
use IndianOpinion\IndexNowBatch\Queue\WpdbQueueRepository;
use IndianOpinion\IndexNowBatch\Url\UrlRules;

/**
 * The SQL repository against a real server: upserts, the unique key,
 * transactions and site scoping, which the unit suite only checks as SQL text.
 */
final class QueueRepositoryTest extends IntegrationTestCase
{
    private const NOW = 1767225600;

    private WpdbQueueRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = new WpdbQueueRepository($this->db);
    }

    private function enqueue(string $url, ?int $postId = null, int $now = self::NOW, int $resubmit = 3600, int $cap = 10000): EnqueueResult
    {
        return $this->repo->enqueue($url, UrlRules::hash($url), $postId, $now, $resubmit, $cap);
    }

    public function testTheSchemaInstallsVerifiesAndCatchesAMissingUniqueKey(): void
    {
        $schema = new Schema($this->db);
        $schema->verify();
        // Installing again is a no-op for dbDelta's CREATE TABLE here; the
        // table is still sound.
        $this->db->query('DROP TABLE ' . self::PREFIX . 'indexnow_batch_queue');
        $schema->install();
        $schema->verify();

        $this->db->query('ALTER TABLE ' . self::PREFIX . 'indexnow_batch_queue DROP INDEX ' . Schema::UNIQUE_KEY);
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('missing the unique key');
        $schema->verify();
    }

    public function testEnqueueAddsThenRefreshesAndMovesQueuedAtForward(): void
    {
        $url = 'https://example.com/a/';
        $this->assertSame(EnqueueResult::ADDED, $this->enqueue($url, 7)->status);
        // Same second, same values: MySQL reports 0 affected rows.
        $this->assertSame(EnqueueResult::REFRESHED, $this->enqueue($url, 7)->status);
        // A minute later: MySQL reports 2, and queued_at moves forward.
        $this->assertSame(EnqueueResult::REFRESHED, $this->enqueue($url, null, self::NOW + 60)->status);

        $rows = $this->repo->list('all', 10);
        $this->assertCount(1, $rows);
        $this->assertSame(self::NOW + 60, $rows[0]->queuedAt);
        $this->assertSame(7, $rows[0]->postId, 'a refresh without a post ID keeps the stored one');
        $this->assertSame(1, $this->repo->countPending());
    }

    public function testUrlsRoundTripByteForByte(): void
    {
        $url = "https://example.com/%E0%A4%A8/it's/" . str_repeat('x', 1900) . '/?q="a"&b=\\';
        $this->enqueue($url, 3);
        $rows = $this->repo->list(QueueRow::PENDING, 1);
        $this->assertSame($url, $rows[0]->url);
        $this->assertSame(UrlRules::hash($url), $rows[0]->hash);
    }

    public function testTheCapEvictsTheOldestPendingRows(): void
    {
        $this->enqueue('https://example.com/1/', null, self::NOW, 3600, 2);
        $this->enqueue('https://example.com/2/', null, self::NOW + 1, 3600, 2);
        $result = $this->enqueue('https://example.com/3/', null, self::NOW + 2, 3600, 2);

        $this->assertSame(1, $result->evicted);
        $urls = array_map(static fn (QueueRow $r): string => $r->url, $this->repo->fetchDue(self::NOW + 10, 10, false, []));
        $this->assertSame(['https://example.com/2/', 'https://example.com/3/'], $urls);
    }

    public function testMoveToSentLeavesARowRefreshedInFlightPending(): void
    {
        $this->enqueue('https://example.com/a/', 1);
        $this->enqueue('https://example.com/b/', 2);
        $fetched = $this->repo->fetchDue(self::NOW, 10, false, []);
        $this->assertCount(2, $fetched);

        // /a/ is saved again while the batch is in flight.
        $this->enqueue('https://example.com/a/', 1, self::NOW + 30);
        $this->repo->moveTo(QueueRow::SENT, $fetched, 200, self::NOW + 40);

        $pending = $this->repo->list(QueueRow::PENDING, 10);
        $this->assertSame(['https://example.com/a/'], array_map(static fn (QueueRow $r): string => $r->url, $pending));
        $sent = $this->repo->list(QueueRow::SENT, 10);
        $this->assertCount(2, $sent, 'both URLs were submitted, so both have a sent row');
        $this->assertSame(['pending' => 1, 'sent' => 2, 'failed' => 0], $this->repo->countByState());
    }

    public function testSendingTheSameUrlAgainUpdatesItsOneSentRow(): void
    {
        $url = 'https://example.com/a/';
        $this->enqueue($url, 1);
        $this->repo->moveTo(QueueRow::SENT, $this->repo->fetchDue(self::NOW, 10, false, []), 200, self::NOW);
        $this->enqueue($url, 1, self::NOW + 7200);
        $this->repo->moveTo(QueueRow::SENT, $this->repo->fetchDue(self::NOW + 7200, 10, false, []), 202, self::NOW + 7200);

        $sent = $this->repo->list(QueueRow::SENT, 10);
        $this->assertCount(1, $sent);
        $this->assertSame(202, $sent[0]->lastHttp);
        $this->assertSame([UrlRules::hash($url) => self::NOW + 7200], $this->repo->lastSent([UrlRules::hash($url), 'unknown']));
    }

    public function testTheResubmitIntervalHoldsARecentlySentUrl(): void
    {
        $url = 'https://example.com/a/';
        $this->enqueue($url, 1);
        $this->repo->moveTo(QueueRow::SENT, $this->repo->fetchDue(self::NOW, 10, false, []), 200, self::NOW);

        $result = $this->enqueue($url, 1, self::NOW + 600, 3600);
        $this->assertSame(EnqueueResult::ADDED, $result->status);
        $this->assertSame(self::NOW + 3600, $result->notBefore);
        $this->assertSame(0, $this->repo->countDue(self::NOW + 600));
        $this->assertSame(1, $this->repo->countDue(self::NOW + 3600));
        $this->assertCount(1, $this->repo->fetchDue(self::NOW + 600, 10, true, []), 'force ignores not-before');
    }

    public function testRetryGroupsAttemptsAndDeletion(): void
    {
        foreach (['a', 'b', 'c'] as $i => $slug) {
            $this->enqueue("https://example.com/{$slug}/", null, self::NOW + $i);
        }
        $ids = array_map(static fn (QueueRow $r): int => $r->id, $this->repo->fetchDue(self::NOW + 5, 10, false, []));
        $this->repo->assignGroup([$ids[0], $ids[1]], 'g1');
        $this->assertCount(1, $this->repo->fetchDue(self::NOW + 5, 10, false, []), 'grouped rows wait for their group');
        $group = $this->repo->fetchNextGroup([]);
        $this->assertSame([$ids[0], $ids[1]], array_map(static fn (QueueRow $r): int => $r->id, $group));
        $this->assertSame([], $this->repo->fetchNextGroup([$ids[0], $ids[1]]));

        $this->repo->recordAttempt([$ids[0]], 500);
        $this->repo->recordAttempt([$ids[0]], 503);
        $this->assertSame(1, $this->repo->deleteAtAttempts([$ids[0], $ids[1]], 2));
        $this->repo->setNotBefore($ids[2], self::NOW + 999);
        // The grouped row left over counts as due; the deferred one does not yet.
        $this->assertSame(1, $this->repo->countDue(self::NOW + 998));
        $this->assertSame(2, $this->repo->countDue(self::NOW + 999));
        $this->assertSame(2, $this->repo->countPending());
    }

    public function testPurgeRemoveAndClear(): void
    {
        $this->enqueue('https://example.com/old/', null, self::NOW - 100);
        $this->enqueue('https://example.com/new/', null, self::NOW);
        $this->enqueue('https://example.com/x/', null, self::NOW);
        $this->assertSame(['pending' => 1, 'sent' => 0, 'failed' => 0], $this->repo->purge(self::NOW - 50, self::NOW - 50, self::NOW - 50));
        $this->assertSame(1, $this->repo->removePending([UrlRules::hash('https://example.com/new/')]));
        $this->assertSame(1, $this->repo->clearPending());
        $this->assertSame(0, $this->repo->countPending());
    }

    public function testEachSiteSeesOnlyItsOwnRowsInTheSharedTable(): void
    {
        $url = 'https://example.com/same/';
        $this->assertSame(EnqueueResult::ADDED, $this->enqueue($url, 1)->status);
        switch_to_blog(2);
        $this->assertSame(0, $this->repo->countPending(), 'site 2 does not see site 1');
        $this->assertSame(EnqueueResult::ADDED, $this->enqueue($url, 1)->status, 'the unique key includes the site');
        $this->enqueue('https://example.com/two/', 2);
        $this->assertSame(2, $this->repo->countPending());
        $this->assertSame(0, $this->repo->clearPending() - 2, 'clear is scoped to site 2');
        $this->enqueue($url, 1);
        restore_current_blog();

        $this->assertSame(1, $this->repo->countPending());
        $this->assertSame(1, $this->repo->deleteSite(2));
        $this->assertSame(1, $this->repo->countPending(), 'deleting site 2 leaves site 1 alone');
        $this->assertSame(1, (int) $this->db->get_var('SELECT COUNT(*) FROM ' . self::PREFIX . 'indexnow_batch_queue'));
    }

    public function testAFailedStatementInMoveToRollsBackTheDelete(): void
    {
        $this->enqueue('https://example.com/a/', 1);
        $fetched = $this->repo->fetchDue(self::NOW, 10, false, []);
        // Make the insert of the sent row fail after the delete has run.
        $this->db->query('ALTER TABLE ' . self::PREFIX . 'indexnow_batch_queue DROP COLUMN retry_group');

        try {
            $this->repo->moveTo(QueueRow::SENT, $fetched, 200, self::NOW);
            $this->fail('moveTo() should throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('insert sent rows failed', $e->getMessage());
        }
        $this->assertSame(1, $this->repo->countPending(), 'the pending row is still there');
    }
}
