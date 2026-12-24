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

namespace local_enrolconditions\local;

use local_enrolconditions\condition\base;
use local_enrolconditions\enforceable;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/cohort/lib.php');
require_once($CFG->dirroot . '/completion/completion_completion.php');
require_once(__DIR__ . '/../fixtures/fake_enforceable.php');

/**
 * Nobody loses an enrolment because the course or cohort a condition names is being deleted or restored.
 *
 * Core removes the enrolments and completions of a course, and the members of a cohort, before the record itself. The
 * checks here run where another cron runner would: in the middle of core's own work, or in a process that checked
 * somebody before it began.
 *
 * @package    local_enrolconditions
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(enforcer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(base::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\enrolcond_courseenrolled\condition::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\enrolcond_coursecompleted\condition::class)]
final class reference_going_away_test extends \advanced_testcase {
    /** @var callable|null What the observer of user_enrolment_deleted runs. */
    protected static $during = null;

    /** @var \local_enrolconditions_fake_enforceable Method of the dependent course. */
    protected \local_enrolconditions_fake_enforceable $plugin;

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->enablecompletion = 1;
        base::reset_existence_cache();
        $this->plugin = new \local_enrolconditions_fake_enforceable();
    }

    #[\Override]
    protected function tearDown(): void {
        self::$during = null;
        base::reset_existence_cache();
        parent::tearDown();
    }

    /**
     * Observer that stands in for another cron runner, checking while core works.
     */
    public static function enrolment_deleted(): void {
        if (self::$during) {
            (self::$during)();
        }
    }

    /**
     * Creates an instance of the fake method in a new course.
     *
     * @param string $type Condition type.
     * @param array $config
     * @param int $action One of the enforceable::ACTION_ constants.
     * @return \stdClass
     */
    protected function create_instance(string $type, array $config, int $action): \stdClass {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $DB->delete_records('enrol', ['courseid' => $course->id, 'enrol' => 'manual']);
        $id = $this->plugin->add_instance($course, [
            'status' => ENROL_INSTANCE_ENABLED,
            'customtext1' => json_encode(['op' => 'and', 'children' => [['type' => $type, 'config' => $config]]]),
            'customint7' => 0,
            'customint8' => $action,
        ]);
        return $DB->get_record('enrol', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Status of an enrolment.
     *
     * @param \stdClass $instance
     * @param int $userid
     * @return string|false False when the enrolment is gone.
     */
    protected function ue_status(\stdClass $instance, int $userid): string|false {
        global $DB;
        return $DB->get_field('user_enrolments', 'status', ['enrolid' => $instance->id, 'userid' => $userid]);
    }

    /**
     * A course with a user enrolled in it who completed it, and one dependent instance per condition on it.
     *
     * @return array [course, user id, instances by condition type]
     */
    protected function prerequisite(): array {
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $userid = (int) $this->getDataGenerator()->create_and_enrol($course, 'student')->id;
        (new \completion_completion(['userid' => $userid, 'course' => $course->id]))->mark_complete();
        $instances = [
            'courseenrolled' => $this->create_instance(
                'courseenrolled',
                ['courseids' => [(int) $course->id], 'mode' => 'any', 'active' => 1],
                enforceable::ACTION_REMOVE
            ),
            'coursecompleted' => $this->create_instance(
                'coursecompleted',
                ['courseid' => (int) $course->id],
                enforceable::ACTION_REMOVE
            ),
        ];
        foreach ($instances as $instance) {
            $this->plugin->enrol_user($instance, $userid);
            // Control: the user meets the conditions.
            $this->assertSame(enforcer::OUTCOME_NOTHING, $this->check($instance, $userid));
        }
        return [$course, $userid, $instances];
    }

    /**
     * Checks an enrolment as this process would.
     *
     * @param \stdClass $instance
     * @param int $userid
     * @return string
     */
    protected function check(\stdClass $instance, int $userid): string {
        return (new enforcer(['manual' => $this->plugin]))->check_user($instance, $userid);
    }

    /**
     * Runs core's work, checking the dependent enrolments each time core deletes an enrolment of the course.
     *
     * @param \stdClass $course
     * @param int $userid
     * @param \stdClass[] $instances
     * @param callable $work
     * @return array[] Outcomes by condition type, one array per check.
     */
    protected function check_during(\stdClass $course, int $userid, array $instances, callable $work): array {
        global $DB;
        $seen = [];
        self::$during = function () use ($course, $userid, $instances, &$seen, $DB): void {
            // The premises: the row is there, and what the conditions look for is gone.
            $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
            $this->assertFalse(is_enrolled(\context_course::instance($course->id), $userid));
            $this->assertFalse($DB->record_exists('course_completions', ['course' => $course->id, 'userid' => $userid]));
            $seen[] = array_map(fn(\stdClass $instance): string => $this->check($instance, $userid), $instances);
        };
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => '\core\event\user_enrolment_deleted',
            'callback' => self::class . '::enrolment_deleted',
        ]]);
        $work();
        self::$during = null;
        $this->resetDebugging();
        return $seen;
    }

    public function test_a_course_being_deleted_removes_nobody(): void {
        [$course, $userid, $instances] = $this->prerequisite();
        $unknown = array_fill_keys(array_keys($instances), enforcer::OUTCOME_UNKNOWN);

        $seen = $this->check_during($course, $userid, $instances, fn() => delete_course($course, false));

        $this->assertSame([$unknown], $seen);
        foreach ($instances as $type => $instance) {
            $this->assertSame((string) ENROL_USER_ACTIVE, (string) $this->ue_status($instance, $userid), $type);
        }
    }

    public function test_a_course_that_stays_still_decides(): void {
        global $DB;
        [$course, $userid, $instances] = $this->prerequisite();
        // Control of the tests around: the same losses in a course nobody deletes or restores remove the enrolments.
        $DB->delete_records('course_completions', ['course' => $course->id]);
        $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($manual, $userid);
        foreach ($instances as $type => $instance) {
            $this->assertSame(enforcer::OUTCOME_REMOVED, $this->check($instance, $userid), $type);
            $this->assertFalse($this->ue_status($instance, $userid), $type);
        }
    }

    public function test_a_restore_that_replaces_the_contents_removes_nobody(): void {
        global $CFG, $USER;
        [$course, $userid, $instances] = $this->prerequisite();
        $source = $this->getDataGenerator()->create_course();
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $source->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $backupid = 'test-' . $source->id . '-' . random_string(6);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $CFG->tempdir . '/backup/' . $backupid);
        $bc->destroy();

        $seen = $this->check_during($course, $userid, $instances, function () use ($backupid, $course, $USER): void {
            $rc = new \restore_controller(
                $backupid,
                $course->id,
                \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL,
                $USER->id,
                \backup::TARGET_EXISTING_DELETING
            );
            $this->assertTrue($rc->execute_precheck());
            $rc->execute_plan();
            $rc->destroy();
        });

        $this->assertSame([array_fill_keys(array_keys($instances), enforcer::OUTCOME_UNKNOWN)], $seen);
        // Control: once the restore ended, what the course says counts again.
        foreach ($instances as $type => $instance) {
            $this->assertSame((string) ENROL_USER_ACTIVE, (string) $this->ue_status($instance, $userid), $type);
            $this->assertSame(enforcer::OUTCOME_REMOVED, $this->check($instance, $userid), $type);
        }
    }

    public function test_only_a_running_restore_of_the_course_makes_a_no_unknown(): void {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $member = (int) $this->getDataGenerator()->create_and_enrol($course, 'student')->id;
        $condition = new \enrolcond_courseenrolled\condition();
        $answer = function (int $userid) use ($condition, $course): ?bool {
            base::reset_existence_cache();
            try {
                return $condition->is_met($userid, new \stdClass(), ['courseids' => [(int) $course->id]]);
            } catch (\moodle_exception $e) {
                $this->assertSame('courserestoring', $e->errorcode);
                return null;
            }
        };
        $running = [
            'backupid' => 'x', 'operation' => \backup::OPERATION_RESTORE, 'type' => \backup::TYPE_1COURSE,
            'itemid' => $course->id, 'format' => \backup::FORMAT_MOODLE, 'interactive' => 0, 'purpose' => 10, 'userid' => 2,
            'status' => \backup::STATUS_EXECUTING, 'execution' => 1, 'executiontime' => 0, 'checksum' => '',
            'timecreated' => time() - WEEKSECS, 'timemodified' => time(), 'progress' => 0, 'controller' => '',
        ];
        $id = $DB->insert_record('backup_controllers', (object) $running);
        $this->assertNull($answer($userid));
        // Somebody found enrolled is enrolled, whatever is running.
        $this->assertTrue($answer($member));

        // Controls: anything else leaves the answer as it is.
        $others = [
            ['operation' => \backup::OPERATION_BACKUP],
            ['type' => \backup::TYPE_1ACTIVITY],
            ['itemid' => $course->id + 1],
            ['status' => \backup::STATUS_FINISHED_ERR],
            ['status' => \backup::STATUS_SETTING_UI],
            ['timemodified' => time() - 2 * DAYSECS],
        ];
        foreach ($others as $change) {
            $DB->update_record('backup_controllers', (object) (['id' => $id] + $change + $running));
            $this->assertFalse($answer($userid), json_encode($change));
        }
        $DB->update_record('backup_controllers', (object) (['id' => $id] + $running));
        $this->assertNull($answer($userid));
    }

    /**
     * Actions that change an enrolment.
     *
     * @return array
     */
    public static function actions(): array {
        return ['suspend' => [enforceable::ACTION_SUSPEND], 'remove' => [enforceable::ACTION_REMOVE]];
    }

    /**
     * A cohort deleted while a process works through the participants.
     *
     * @param int $action
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('actions')]
    public function test_a_cohort_deleted_during_a_run_changes_nobody(int $action): void {
        $cohort = $this->getDataGenerator()->create_cohort();
        $instance = $this->create_instance('cohort', ['cohortid' => (int) $cohort->id], $action);
        $users = [];
        for ($i = 0; $i < 3; $i++) {
            $users[$i] = (int) $this->getDataGenerator()->create_user()->id;
            cohort_add_member($cohort->id, $users[$i]);
            $this->plugin->enrol_user($instance, $users[$i]);
        }
        // This process checked one participant, so it knows that the cohort exists.
        $this->assertSame(enforcer::OUTCOME_NOTHING, $this->check($instance, $users[0]));
        // Control: leaving the cohort is a reason to act.
        cohort_remove_member($cohort->id, $users[1]);
        $this->assertContains($this->check($instance, $users[1]), [enforcer::OUTCOME_SUSPENDED, enforcer::OUTCOME_REMOVED]);
        $this->assertNotSame((string) ENROL_USER_ACTIVE, (string) $this->ue_status($instance, $users[1]));

        cohort_delete_cohort($cohort);

        $this->assertSame(enforcer::OUTCOME_UNKNOWN, $this->check($instance, $users[2]));
        $this->assertDebuggingCalled();
        $this->assertSame((string) ENROL_USER_ACTIVE, (string) $this->ue_status($instance, $users[2]));
    }

    /**
     * A cohort whose row goes between the read of its existence and the end of the decision.
     *
     * @param int $action
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('actions')]
    public function test_a_cohort_deleted_during_the_decision_changes_nobody(int $action): void {
        $enforcer = new class (['manual' => $this->plugin]) extends enforcer {
            /** @var int Evaluations so far. */
            public int $evaluations = 0;

            /** @var callable|null Runs after the evaluation under the lock. */
            public $after = null;

            #[\Override]
            protected function evaluate_value(enforceable $plugin, \stdClass $instance, int $userid): ?bool {
                $value = parent::evaluate_value($plugin, $instance, $userid);
                if (++$this->evaluations === 2 && $this->after) {
                    ($this->after)();
                }
                return $value;
            }
        };
        foreach (['gone' => enforcer::OUTCOME_UNKNOWN, 'control' => null] as $case => $expected) {
            $cohort = $this->getDataGenerator()->create_cohort();
            $userid = (int) $this->getDataGenerator()->create_user()->id;
            $instance = $this->create_instance('cohort', ['cohortid' => (int) $cohort->id], $action);
            $this->plugin->enrol_user($instance, $userid);
            $enforcer->evaluations = 0;
            $enforcer->after = $case === 'gone' ? fn() => cohort_delete_cohort($cohort) : null;
            $outcome = $enforcer->check_user($instance, $userid);
            if ($expected !== null) {
                $this->assertSame($expected, $outcome);
                $this->assertDebuggingCalled();
                $this->assertSame((string) ENROL_USER_ACTIVE, (string) $this->ue_status($instance, $userid));
            } else {
                $this->assertContains($outcome, [enforcer::OUTCOME_SUSPENDED, enforcer::OUTCOME_REMOVED]);
            }
        }
    }
}
