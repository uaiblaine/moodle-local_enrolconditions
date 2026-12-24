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

/**
 * Event observers of local_enrolconditions.
 *
 * @package    local_enrolconditions
 * @copyright  2026 Kelson Medeiros <kelsoncm@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\user_enrolment_updated',
        'callback' => '\local_enrolconditions\observer::user_enrolment_updated',
    ],
    [
        'eventname' => '\core\event\user_enrolment_deleted',
        'callback' => '\local_enrolconditions\observer::user_enrolment_deleted',
    ],
    [
        'eventname' => '\core\event\enrol_instance_created',
        'callback' => '\local_enrolconditions\observer::enrol_instance_changed',
    ],
    [
        'eventname' => '\core\event\enrol_instance_updated',
        'callback' => '\local_enrolconditions\observer::enrol_instance_changed',
    ],
    [
        'eventname' => '\core\event\enrol_instance_deleted',
        'callback' => '\local_enrolconditions\observer::enrol_instance_deleted',
    ],
    [
        // Once more after the commit, for the nodes that read the instances while the transaction was open.
        'eventname' => '\core\event\enrol_instance_created',
        'callback' => '\local_enrolconditions\observer::enrol_instance_committed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\enrol_instance_updated',
        'callback' => '\local_enrolconditions\observer::enrol_instance_committed',
        'internal' => false,
    ],
    [
        'eventname' => '\core\event\enrol_instance_deleted',
        'callback' => '\local_enrolconditions\observer::enrol_instance_committed',
        'internal' => false,
    ],
    [
        // Queues a re-check on the events observed by the conditions (check mode "events"); evaluates nothing.
        'eventname' => '*',
        'callback' => '\local_enrolconditions\observer::any_event',
    ],
];
