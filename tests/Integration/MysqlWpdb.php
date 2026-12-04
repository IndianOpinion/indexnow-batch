<?php

declare(strict_types=1);

namespace IndianOpinion\IndexNowBatch\Tests\Integration;

/**
 * A $wpdb over a real MySQL connection, for the integration suite.
 *
 * It keeps the parts of wpdb the plugin relies on: query() returns the
 * affected row count for writes (1 insert, 2 update, 0 unchanged on an
 * upsert, as wpdb does without MYSQL_CLIENT_FLAGS) and the row count for
 * reads, false on error with last_error set; values come back as strings;
 * the session drops the SQL modes wpdb::set_sql_mode() drops. prepare()
 * handles %d, %s, %f and %% with real escaping. It is not WordPress's own
 * wpdb, so it proves the SQL against the server, not wpdb itself.
 */
final class MysqlWpdb extends \wpdb
{
    /** The modes wpdb::set_sql_mode() removes. */
    private const INCOMPATIBLE_MODES = [
        'NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI',
    ];

    private \mysqli $link;

    public function __construct(string $host, int $port, string $user, string $password, string $name, string $prefix)
    {
        mysqli_report(MYSQLI_REPORT_OFF);
        $link = mysqli_init();
        if ($link === false || !$link->real_connect($host, $user, $password, $name, $port, null, 0)) {
            throw new \RuntimeException('cannot connect to the test database: ' . mysqli_connect_error());
        }
        $this->link = $link;
        $this->link->set_charset('utf8mb4');
        $modes = array_filter(
            explode(',', (string) $this->get_var('SELECT @@SESSION.sql_mode')),
            static fn (string $mode): bool => $mode !== '' && !in_array($mode, self::INCOMPATIBLE_MODES, true)
        );
        $this->query("SET SESSION sql_mode = '" . $this->link->real_escape_string(implode(',', $modes)) . "'");
        $this->prefix = $prefix;
        $this->base_prefix = $prefix;
        $this->options = $prefix . 'options';
    }

    public function prepare(string $query, mixed ...$args): string
    {
        if (count($args) === 1 && is_array($args[0])) {
            $args = array_values($args[0]);
        }
        $i = 0;

        return (string) preg_replace_callback('/%%|%[dsf]/', function (array $m) use (&$i, $args): string {
            if ($m[0] === '%%') {
                return '%';
            }
            $value = $args[$i++] ?? '';
            if ($m[0] === '%d') {
                return (string) (int) $value;
            }
            if ($m[0] === '%f') {
                return (string) (float) $value;
            }

            return "'" . $this->link->real_escape_string((string) $value) . "'";
        }, $query);
    }

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
    }

    public function query(string $sql): int|bool
    {
        $this->queries[] = $sql;
        $this->last_error = '';
        $result = $this->link->query($sql);
        if ($result === false) {
            $this->last_error = $this->link->error;

            return false;
        }
        if ($result instanceof \mysqli_result) {
            $count = $result->num_rows;
            $result->free();

            return $count;
        }
        $this->rows_affected = (int) $this->link->affected_rows;

        return $this->rows_affected;
    }

    /**
     * @return list<array<string, mixed>>|null Null on error.
     */
    private function select(string $sql): ?array
    {
        $this->queries[] = $sql;
        $this->last_error = '';
        $result = $this->link->query($sql);
        if ($result === false) {
            $this->last_error = $this->link->error;

            return null;
        }
        if (!$result instanceof \mysqli_result) {
            return [];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();

        return $rows;
    }

    public function get_var(string $sql): mixed
    {
        $rows = $this->select($sql);
        if ($rows === null || $rows === []) {
            return null;
        }

        return array_values($rows[0])[0] ?? null;
    }

    public function get_row(string $sql, string $output = 'OBJECT'): mixed
    {
        $rows = $this->select($sql);
        if ($rows === null || $rows === []) {
            return null;
        }

        return $output === ARRAY_A ? $rows[0] : (object) $rows[0];
    }

    /**
     * @return list<mixed>
     */
    public function get_col(string $sql, int $column = 0): array
    {
        $out = [];
        foreach ($this->select($sql) ?? [] as $row) {
            $out[] = array_values($row)[$column] ?? null;
        }

        return $out;
    }

    public function get_results(string $sql, string $output = 'OBJECT'): mixed
    {
        $rows = $this->select($sql);
        if ($rows === null) {
            return null;
        }

        return $output === ARRAY_A ? $rows : array_map(static fn (array $row): object => (object) $row, $rows);
    }

    public function disconnect(): void
    {
        $this->link->close();
    }
}
