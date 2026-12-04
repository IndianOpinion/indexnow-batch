<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch\Tests\Integration;

use IndianOpinion\IndexNowBatch\Flush\Lock;
use IndianOpinion\IndexNowBatch\Flush\WpdbLockStore;

/**
 * The flush lock against a real options table, with two connections so the
 * second process is really a second session.
 */
final class LockStoreTest extends IntegrationTestCase
{
    private function second(): MysqlWpdb
    {
        return new MysqlWpdb(
            (string) getenv('INDEXNOW_BATCH_DB_HOST'),
            (int) (getenv('INDEXNOW_BATCH_DB_PORT') ?: 3306),
            (string) (getenv('INDEXNOW_BATCH_DB_USER') ?: 'root'),
            (string) (getenv('INDEXNOW_BATCH_DB_PASSWORD') ?: ''),
            (string) (getenv('INDEXNOW_BATCH_DB_NAME') ?: 'indexnow_batch_test'),
            self::PREFIX
        );
    }

    public function testOnlyOneSessionHoldsTheLockAndAnExpiredOneIsTakenOver(): void
    {
        $other = $this->second();
        $now = 1767225600;
        $first = new Lock(new WpdbLockStore($this->db));
        $second = new Lock(new WpdbLockStore($other));

        $this->assertTrue($first->acquire($now));
        $this->assertFalse($second->acquire($now));
        $first->release();
        $this->assertTrue($second->acquire($now));
        $this->assertFalse($first->acquire($now + Lock::TTL - 1));
        $this->assertTrue($first->acquire($now + Lock::TTL), 'an expired lock is taken over');
        $this->assertFalse($second->acquire($now + Lock::TTL));
        $other->disconnect();
    }

    public function testStoreOperationsAreConditional(): void
    {
        $store = new WpdbLockStore($this->db);
        $this->assertTrue($store->add('inb_lock', 'a'));
        $this->assertFalse($store->add('inb_lock', 'b'), 'INSERT IGNORE keeps the first row');
        $this->assertSame('a', $store->get('inb_lock'));
        $this->assertFalse($store->replace('inb_lock', 'wrong', 'c'));
        $this->assertTrue($store->replace('inb_lock', 'a', 'c'));
        $this->assertFalse($store->delete('inb_lock', 'a'));
        $this->assertTrue($store->delete('inb_lock', 'c'));
        $this->assertNull($store->get('inb_lock'));
    }
}
