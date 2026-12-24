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

// Project implemented by the "Recovery, Transformation and Resilience Plan.
// Funded by the European Union - Next GenerationEU".
//
// Produced by the UNIMOODLE University Group: Universities of
// Valladolid, Complutense de Madrid, UPV/EHU, León, Salamanca,
// Illes Balears, Valencia, Rey Juan Carlos, La Laguna, Zaragoza, Málaga,
// Córdoba, Extremadura, Vigo, Las Palmas de Gran Canaria y Burgos.

/**
 * Rule assignment helper.
 *
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\helper;

use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use local_notificationsagent\task\schedule_rules_task;

/**
 * Manages the categories and courses a rule or template is assigned to.
 */
class rule_assignment {
    /**
     * Seconds an assignment waits for the lock of the rule.
     */
    private const LOCK_TIMEOUT = 10;

    /**
     * Get the categories and courses assigned to a rule.
     *
     * @param int $ruleid Rule id
     * @return array Array with keys 'category' and 'course'
     */
    public static function get_assigned_contexts(int $ruleid): array {
        $rule = rule::create_instance($ruleid);
        return $rule->get_assignedcontext();
    }

    /**
     * Replace the categories and courses assigned to a rule.
     *
     * The rule keeps its own default row, the course it belongs to (the site course for a template or a
     * site rule): the owner's pages find their rule there, so an assignment adds targets beside it and
     * never moves it. Repeated ids are written once, and the rows are replaced in one transaction, under a lock
     * of the rule: the check, the default row and the write see one state, and a caller that cannot have the lock
     * writes nothing.
     *
     * @param int $ruleid Rule id
     * @param array $categories Category ids
     * @param array $courses Course ids
     * @throws \moodle_exception assignlocked when another assignment of the rule holds the lock
     */
    public static function set_assigned_contexts(int $ruleid, array $categories = [], array $courses = []): void {
        global $DB;

        // Two assigners racing each read the rows the other is about to replace: the check of what each may add or
        // remove, the default row and the replacement are one step under a lock of the rule.
        $lock = \core\lock\lock_config::get_lock_factory('local_notificationsagent')
            ->get_lock('ruleassign_' . $ruleid, self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('assignlocked', 'local_notificationsagent');
        }
        try {
            self::require_targets_allowed($ruleid, $categories, $courses);
            $instance = rule::create_instance($ruleid);
            $before = $instance->get_assignedcontext();
            $default = (int) $instance->get_default_context() ?: (int) SITEID;
            $categories = array_values(array_unique(array_map('intval', $categories)));
            $courses = array_values(array_diff(array_unique(array_map('intval', $courses)), [$default]));

            $transaction = $DB->start_delegated_transaction();
            $DB->delete_records('notificationsagent_context', ['ruleid' => $ruleid]);
            $instance->set_default_context($default);

            if (!empty($categories)) {
                $paramscat = [];
                foreach ($categories as $category) {
                    $paramscat[] = [
                        'ruleid' => $ruleid,
                        'contextid' => CONTEXT_COURSECAT,
                        'objectid' => $category,
                    ];
                }
                $DB->insert_records('notificationsagent_context', $paramscat);
            }

            if (!empty($courses)) {
                $paramscourse = [];
                foreach ($courses as $course) {
                    $paramscourse[] = [
                        'ruleid' => $ruleid,
                        'contextid' => CONTEXT_COURSE,
                        'objectid' => $course,
                    ];
                }
                $DB->insert_records('notificationsagent_context', $paramscourse);
            }
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }

        notificationsagent::invalidate_conditions_cache();
        schedule_rules_task::queue(
            $ruleid,
            array_diff($courses, $before['course']),
            array_diff($categories, $before['category'])
        );
    }

    /**
     * Refuses a replacement that adds or removes a course or category the user may not assign to.
     *
     * The rule's actions run in every course it is assigned to, so the right to assign is asked in
     * each target's own context, not only in the rule's course; a target kept as it was is not
     * asked. A course or category that is missing, or that the user may not see, reads as refused,
     * and so does the site course, which is the rule's own default row.
     *
     * @param int $ruleid Rule id
     * @param array $categories Category ids requested
     * @param array $courses Course ids requested
     * @throws \moodle_exception nopermissions
     */
    public static function require_targets_allowed(int $ruleid, array $categories, array $courses): void {
        $capability = 'local/notificationsagent:assignrule';
        $refusal = new \moodle_exception('nopermissions', '', '', get_capability_string($capability));
        $current = rule::create_instance($ruleid)->get_assignedcontext();
        $current['course'] = array_diff(array_map('intval', $current['course']), [SITEID]);
        $categories = array_map('intval', $categories);
        $courses = array_map('intval', $courses);
        $current['category'] = array_map('intval', $current['category']);

        // An added target must exist; a removed one that no longer exists is let go unasked.
        $added = array_diff($categories, $current['category']);
        foreach (array_unique(array_merge($added, array_diff($current['category'], $categories))) as $categoryid) {
            $category = \core_course_category::get($categoryid, IGNORE_MISSING);
            $context = \context_coursecat::instance($categoryid, IGNORE_MISSING);
            if (!$context && !in_array($categoryid, $added, true)) {
                continue;
            }
            if (!$category || !$context || !has_capability($capability, $context)) {
                throw $refusal;
            }
        }

        $added = array_diff($courses, $current['course']);
        foreach (array_unique(array_merge($added, array_diff($current['course'], $courses))) as $courseid) {
            $context = (int) $courseid === (int) SITEID ? false : \context_course::instance($courseid, IGNORE_MISSING);
            if (!$context && (int) $courseid !== (int) SITEID && !in_array($courseid, $added, true)) {
                continue;
            }
            if (!$context || !has_capability($capability, $context)) {
                throw $refusal;
            }
        }
    }

    /**
     * Set the forced field of a rule if the user can force rules.
     *
     * @param int $ruleid Rule id
     * @param int $forced Value sent by the assignment modal
     */
    public static function set_forced(int $ruleid, int $forced): void {
        global $DB;

        $instance = rule::create_instance($ruleid);
        $context = \context_course::instance(SITEID);
        if (has_capability('local/notificationsagent:forcerule', $context)) {
            $request = new \stdClass();
            $request->id = $instance->get_id();
            $request->forced = !$forced ? rule::FORCED_RULE : rule::NONFORCED_RULE;

            $DB->update_record('notificationsagent_rule', $request);
        }
    }
}
