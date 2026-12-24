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

namespace local_enrolconditions;

/**
 * Stands in for the global database: passes every call on and records which were made, in order.
 *
 * It shows what a site with read replicas needs and this one has not: that the tables were marked for the primary
 * before they were read.
 *
 * @package    local_enrolconditions
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_database {
    /** @var string[] Calls in order: the method name, with the tables for mark_tables_for_primary(). */
    public array $log = [];

    /**
     * Constructor.
     *
     * @param \moodle_database $db The real database.
     */
    public function __construct(
        /** @var \moodle_database The real database. */
        protected \moodle_database $db,
    ) {
    }

    /**
     * Records a call and passes it on.
     *
     * @param string $name
     * @param array $arguments
     * @return mixed
     */
    public function __call(string $name, array $arguments): mixed {
        $this->log[] = $name === 'mark_tables_for_primary' ? 'mark ' . implode(',', $arguments) : $name;
        return $this->db->$name(...$arguments);
    }

    /**
     * Runs some work with the global database recorded.
     *
     * @param callable $work
     * @return string[] The calls.
     */
    public static function record(callable $work): array {
        global $DB;
        $real = $DB;
        $recorder = new self($real);
        $DB = $recorder;
        try {
            $work();
        } finally {
            $DB = $real;
        }
        return $recorder->log;
    }
}
