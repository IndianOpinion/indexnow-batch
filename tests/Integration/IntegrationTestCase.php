<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch\Tests\Integration;

use IndianOpinion\IndexNowBatch\Queue\Schema;
use PHPUnit\Framework\TestCase;
use WpStubs;

/**
 * Runs against a real MySQL or MariaDB server named by environment
 * variables, and skips when INDEXNOW_BATCH_DB_HOST is not set. Every test
 * starts from fresh tables under the `inbtest_` prefix and drops them after.
 * Use a database that holds nothing else.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected const PREFIX = 'inbtest_';

    protected MysqlWpdb $db;

    protected function setUp(): void
    {
        $host = getenv('INDEXNOW_BATCH_DB_HOST');
        if (!is_string($host) || $host === '') {
            $this->markTestSkipped('Set INDEXNOW_BATCH_DB_HOST (and _PORT, _USER, _PASSWORD, _NAME) to run the integration suite.');
        }
        WpStubs::reset();
        $this->db = new MysqlWpdb(
            $host,
            (int) (getenv('INDEXNOW_BATCH_DB_PORT') ?: 3306),
            (string) (getenv('INDEXNOW_BATCH_DB_USER') ?: 'root'),
            (string) (getenv('INDEXNOW_BATCH_DB_PASSWORD') ?: ''),
            (string) (getenv('INDEXNOW_BATCH_DB_NAME') ?: 'indexnow_batch_test'),
            self::PREFIX
        );
        $GLOBALS['wpdb'] = $this->db;
        $this->dropTables();
        // The core options table, as far as the lock needs it.
        $this->db->query('CREATE TABLE ' . self::PREFIX . 'options ('
            . ' option_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,'
            . " option_name varchar(191) NOT NULL DEFAULT '',"
            . ' option_value longtext NOT NULL,'
            . " autoload varchar(20) NOT NULL DEFAULT 'yes',"
            . ' PRIMARY KEY (option_id), UNIQUE KEY option_name (option_name)'
            . ') ' . $this->db->get_charset_collate());
        (new Schema($this->db))->install();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->dropTables();
            $this->db->disconnect();
        }
    }

    private function dropTables(): void
    {
        $this->db->query('DROP TABLE IF EXISTS ' . self::PREFIX . 'indexnow_batch_queue, ' . self::PREFIX . 'options');
    }
}
