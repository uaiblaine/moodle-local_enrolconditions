<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace enrolcond_sqlquery\local;

/**
 * Queries defined by the administrator, and their results.
 *
 * A query is a single SELECT (or WITH ... SELECT) that returns a column "username". It may use the parameter
 * :courseid, the course of the enrolment method. Only administrators (moodle/site:config) define queries; teachers
 * only choose one by its name, and every teacher who can configure an enrolment instance can use every list (and
 * learn from the outcome whether a user is in it).
 *
 * check_text() is a guard against accidents, not a security boundary: a keyword denylist over SQL the administrator
 * wrote cannot prove a statement read-only. The queries run with Moodle's database permissions; review them as code.
 *
 * Results are kept in the MUC application cache 'results' (shared by every node) for the configured time, keyed by
 * the SQL alone when it has no :courseid and by the SQL and the course otherwise. One node refreshes an expired
 * entry under a lock while the others serve the expired one.
 *
 * A check of one user reads the whole list, so a list has a maximum size (the setting maxusernames). A longer one is not
 * kept in memory or in the cache, and the condition is unknown until the administrator shortens it or raises the limit.
 *
 * @package    enrolcond_sqlquery
 * @copyright  2026 Kelson Medeiros <kelsoncm@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class queries {
    /** @var string Component. */
    public const COMPONENT = 'enrolcond_sqlquery';

    /** @var int Default number of query slots in the settings. */
    public const DEFAULT_SLOTS = 3;

    /** @var int Maximum number of query slots. */
    public const MAX_SLOTS = 20;

    /** @var string Words that a query cannot contain. */
    public const FORBIDDEN = '/\b(insert|update|delete|drop|alter|create|truncate|grant|revoke|copy|call|exec|execute|merge|'
        . 'replace|lock|unlock|vacuum|analyze|set|reset|load|handler|rename|comment|into|outfile|dumpfile|pg_sleep|sleep|'
        . 'benchmark|dblink|lo_import|lo_export|pg_read_file|pg_read_binary_file|pg_ls_dir)\b/i';

    /** @var int Default maximum number of usernames in a list; about 50 MB of memory while a user is checked. */
    public const DEFAULT_MAX_USERNAMES = 500000;

    /**
     * @var int Seconds a process keeps a result when the cache time is 0. Long enough for a scheduled re-check to test
     *     a chunk of participants on one run of the query, too short for a check to notice.
     */
    public const UNCACHED_TTL = 5;

    /** @var array[] Results by query and course in this process, as {@see read()} gives them. */
    protected static array $results = [];

    /** @var int Seconds a request waits for another node's refresh when it has no result to serve meanwhile. */
    public const LOCK_WAIT = 10;

    /**
     * Number of query slots.
     *
     * @return int
     */
    public static function get_slots(): int {
        $slots = (int) get_config(self::COMPONENT, 'slots');
        return min(self::MAX_SLOTS, max(1, $slots ?: self::DEFAULT_SLOTS));
    }

    /**
     * Maximum number of usernames a query may return.
     *
     * @return int
     */
    public static function get_max_usernames(): int {
        $max = (int) get_config(self::COMPONENT, 'maxusernames');
        return $max > 0 ? $max : self::DEFAULT_MAX_USERNAMES;
    }

    /**
     * Queries with a name and SQL.
     *
     * @return array[] ['name' => ..., 'sql' => ...] by slot key ("1", "2"...).
     */
    public static function get_queries(): array {
        $queries = [];
        for ($i = 1; $i <= self::get_slots(); $i++) {
            $name = trim((string) get_config(self::COMPONENT, 'query' . $i . 'name'));
            $sql = trim((string) get_config(self::COMPONENT, 'query' . $i . 'sql'));
            if ($name !== '' && $sql !== '') {
                $queries[(string) $i] = ['name' => $name, 'sql' => $sql];
            }
        }
        return $queries;
    }

    /**
     * Problem with the text of a query, without running it.
     *
     * @param string $sql
     * @return string|null Error message, or null when the text is acceptable.
     */
    public static function check_text(string $sql): ?string {
        $sql = trim($sql);
        if (!preg_match('/^(select|with)\b/i', $sql)) {
            return get_string('errorselect', self::COMPONENT);
        }
        if (str_contains($sql, ';')) {
            return get_string('errorsemicolon', self::COMPONENT);
        }
        // Comments could hide the rest of the wrapping query.
        if (str_contains($sql, '--') || str_contains($sql, '/*') || str_contains($sql, '#')) {
            return get_string('errorcomment', self::COMPONENT);
        }
        if (preg_match(self::FORBIDDEN, $sql, $matches)) {
            return get_string('errorforbidden', self::COMPONENT, $matches[1]);
        }
        return null;
    }

    /**
     * Parameters of a query.
     *
     * @param string $sql
     * @param int $courseid
     * @return array
     */
    protected static function params(string $sql, int $courseid): array {
        return preg_match('/:courseid\b/', $sql) ? ['courseid' => $courseid] : [];
    }

    /**
     * Refuses to run a query that is not acceptable, or any query while a transaction is open.
     *
     * @param string $sql
     * @throws \moodle_exception
     */
    protected static function require_runnable(string $sql): void {
        global $DB;
        // The one place that refuses to run the admin's SQL inside the caller's transaction: every path that runs it
        // asks here, and a failing query would abort that transaction (for example, an event observer's).
        if ($DB->is_transaction_started()) {
            throw new \moodle_exception('errortransaction', self::COMPONENT);
        }
        $error = self::check_text($sql);
        if ($error !== null) {
            throw new \moodle_exception('errorquery', self::COMPONENT, '', $error);
        }
    }

    /**
     * Number of different usernames a query returns, without reading them. Refuses while a transaction is open.
     *
     * @param string $sql
     * @param int $courseid
     * @return int
     * @throws \moodle_exception When the text is not acceptable, the query fails or a transaction is open.
     */
    public static function count(string $sql, int $courseid): int {
        global $DB;
        self::require_runnable($sql);
        return (int) $DB->count_records_sql(
            'SELECT COUNT(DISTINCT enrolcondq.username) FROM (' . $sql . ') enrolcondq',
            self::params($sql, $courseid)
        );
    }

    /**
     * Runs a query. Refuses while a transaction is open.
     *
     * @param string $sql
     * @param int $courseid
     * @param int $limit 0 for all rows.
     * @return bool[] Usernames in lower case, as keys.
     * @throws \moodle_exception When the text is not acceptable, the query fails or a transaction is open.
     */
    public static function run(string $sql, int $courseid, int $limit = 0): array {
        return self::fetch($sql, $courseid, $limit)[0];
    }

    /**
     * Runs a query, and tells how many rows it gave: names that differ only in case are one key and two rows.
     *
     * @param string $sql
     * @param int $courseid
     * @param int $limit 0 for all rows.
     * @return array [usernames in lower case as keys, number of rows].
     * @throws \moodle_exception When the text is not acceptable, the query fails or a transaction is open.
     */
    protected static function fetch(string $sql, int $courseid, int $limit): array {
        global $DB;
        self::require_runnable($sql);
        $rs = $DB->get_recordset_sql(
            'SELECT DISTINCT enrolcondq.username FROM (' . $sql . ') enrolcondq',
            self::params($sql, $courseid),
            0,
            $limit
        );
        $usernames = [];
        $rows = 0;
        foreach ($rs as $row) {
            $rows++;
            $usernames[\core_text::strtolower((string) $row->username)] = true;
        }
        $rs->close();
        return [$usernames, $rows];
    }

    /**
     * Cache key of the results of a query for a course.
     *
     * @param string $sql
     * @param int $courseid
     * @return string The SQL hash alone when the query does not use :courseid, so its one list is run and stored
     *     once for every course.
     */
    public static function cache_key(string $sql, int $courseid): string {
        return self::params($sql, $courseid) ? sha1($sql) . '_' . $courseid : sha1($sql);
    }

    /**
     * Usernames returned by a defined query for a course, cached for the configured time.
     *
     * This process keeps the last results too, for as long as the shared cache may serve them: cron runs for many
     * minutes, and a list must not outlive its cache time there. With a cache time of 0 nothing is shared and this
     * process keeps a result for UNCACHED_TTL seconds. Otherwise an expired or missing entry is refreshed by one
     * request at a time, under a core lock (every node shares it): while one runs the query, the others serve the
     * expired entry, or wait up to LOCK_WAIT seconds when there is none.
     *
     * @param string $key Slot key.
     * @param int $courseid
     * @return bool[] Usernames in lower case, as keys.
     * @throws \moodle_exception When the query no longer exists or fails, inside a transaction with nothing to serve,
     *     when another refresh holds the lock past the wait, or when the list is longer than get_max_usernames().
     */
    public static function get_usernames(string $key, int $courseid): array {
        $queries = self::get_queries();
        if (!isset($queries[$key])) {
            throw new \moodle_exception('errormissing', self::COMPONENT, '', $key);
        }
        $sql = $queries[$key]['sql'];
        $cachekey = self::cache_key($sql, $courseid);
        $ttl = (int) get_config(self::COMPONENT, 'cachettl');
        $entry = self::$results[$cachekey] ?? null;
        if ($entry === null || !self::is_current($entry, $ttl > 0 ? $ttl : self::UNCACHED_TTL)) {
            $entry = $ttl > 0 ? self::get_cached($sql, $courseid, $cachekey, $ttl) : self::read($sql, $courseid);
            self::remember($cachekey, $entry);
        }
        if ($entry['usernames'] === null) {
            throw new \moodle_exception('errortoomany', self::COMPONENT, '', $entry['max']);
        }
        return $entry['usernames'];
    }

    /**
     * Whether an entry still answers: young enough and, when it says the list is too long, read with a limit at least as
     * high as the one of now. An administrator who raises the limit does not wait for the cache time.
     *
     * @param array $entry
     * @param int $ttl Seconds an entry is kept.
     * @return bool
     */
    protected static function is_current(array $entry, int $ttl): bool {
        if ($entry['usernames'] === null && $entry['max'] < self::get_max_usernames()) {
            return false;
        }
        return $entry['time'] > time() - $ttl;
    }

    /**
     * Keeps a result in this process, with as many of the previous ones as fit in the size of one full list.
     *
     * @param string $cachekey
     * @param array $entry
     */
    protected static function remember(string $cachekey, array $entry): void {
        $room = self::get_max_usernames() - count($entry['usernames'] ?? []);
        $kept = [$cachekey => $entry];
        foreach (array_slice(array_diff_key(self::$results, $kept), 0, 9, true) as $key => $older) {
            $room -= count($older['usernames'] ?? []);
            if ($room >= 0) {
                $kept[$key] = $older;
            }
        }
        self::$results = $kept;
    }

    /**
     * Runs a query and gives the entry to keep.
     *
     * @param string $sql
     * @param int $courseid
     * @return array ['time' => when it was read, 'usernames' => bool[], null when the list is longer than allowed,
     *     'max' => the limit it was read with].
     * @throws \moodle_exception
     */
    protected static function read(string $sql, int $courseid): array {
        $max = self::get_max_usernames();
        [$usernames, $rows] = self::fetch($sql, $courseid, $max + 1);
        return ['time' => time(), 'usernames' => $rows > $max ? null : $usernames, 'max' => $max];
    }

    /**
     * Results from the shared cache, refreshed by one request at a time.
     *
     * @param string $sql
     * @param int $courseid
     * @param string $cachekey
     * @param int $ttl Configured cache time, in seconds.
     * @return array Entry of the cache, as {@see read()} gives it; a list that is too long is kept as well, so that the
     *     query does not run on every check.
     * @throws \moodle_exception
     */
    protected static function get_cached(string $sql, int $courseid, string $cachekey, int $ttl): array {
        global $DB;
        $cache = \cache::make(self::COMPONENT, 'results');
        $cached = $cache->get($cachekey);
        if ($cached !== false && self::is_current($cached, $ttl)) {
            return $cached;
        }
        if ($cached !== false && $DB->is_transaction_started()) {
            // Not refreshed inside the caller's transaction (run() refuses it): the expired entry is served.
            return $cached;
        }

        $factory = \core\lock\lock_config::get_lock_factory(self::COMPONENT);
        $lock = $factory->get_lock($cachekey, $cached !== false ? 0 : self::LOCK_WAIT);
        if (!$lock) {
            // Another request is refreshing it: serve what there is.
            $cached = $cached !== false ? $cached : $cache->get($cachekey);
            if ($cached !== false) {
                return $cached;
            }
            throw new \moodle_exception('errorbusy', self::COMPONENT);
        }
        try {
            // The request that held the lock may have refreshed it meanwhile.
            $fresh = $cache->get($cachekey);
            if ($fresh !== false && self::is_current($fresh, $ttl)) {
                return $fresh;
            }
            try {
                $entry = self::read($sql, $courseid);
            } catch (\Throwable $e) {
                // An expired entry is not served after the query failed: the next request tries again.
                $cache->delete($cachekey);
                throw $e;
            }
            $cache->set($cachekey, $entry);
            return $entry;
        } finally {
            $lock->release();
        }
    }

    /**
     * Forgets the results kept in this process and in the shared cache, for tests.
     */
    public static function reset_caches(): void {
        self::$results = [];
        \cache::make(self::COMPONENT, 'results')->purge();
    }
}
