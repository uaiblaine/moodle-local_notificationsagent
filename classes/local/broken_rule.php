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
 * Pausing a rule that can no longer run.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\local;

use local_notificationsagent\helper\helper;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use local_notificationsagent\task\notify_broken_rule_task;

/**
 * Pauses a broken rule for the system, not for a user.
 *
 * The cron and the event observers find a rule broken with nobody's permission in play, so the pause
 * is a plain write; {@see \local_notificationsagent\external\update_rule_status} is the user's door,
 * and its capability check would make the outcome depend on who deleted the activity or ran the cron.
 */
final class broken_rule {
    /**
     * Pause the rule on every course it applies to.
     *
     * @param int $ruleid Rule id
     * @return void
     */
    public static function pause(int $ruleid): void {
        global $DB;

        $DB->set_field('notificationsagent_rule', 'status', rule::PAUSE_RULE, ['id' => $ruleid]);
        notificationsagent::invalidate_conditions_cache();
    }

    /**
     * Whether the rule is assigned to this one course and nothing else, so pausing it stops it nowhere else.
     *
     * A site template keeps its row on the site course and a category rule its category row, so neither is.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course id
     * @return bool
     */
    public static function is_single_course_rule(int $ruleid, int $courseid): bool {
        global $DB;

        $rows = $DB->get_records('notificationsagent_context', ['ruleid' => $ruleid], '', 'id, contextid, objectid');
        $row = reset($rows);

        return count($rows) === 1 && (int) $row->contextid === CONTEXT_COURSE && (int) $row->objectid === $courseid;
    }

    /**
     * Non-deleted rules, the active ones by default, assigned to the course, directly or through its category or a parent category.
     *
     * The observers that find a deleted activity, group or grouping ask only these rules: a rule of another
     * course names items this course does not have, so its validation here would fail without being broken.
     *
     * @param int $courseid Course id
     * @param bool $paused The paused ones too
     * @return array Rule ids as keys, true as values
     */
    public static function rules_applying_to_course(int $courseid, bool $paused = false): array {
        global $DB;

        $categoryids = [];
        $categoryid = $DB->get_field('course', 'category', ['id' => $courseid]);
        if ($categoryid && ($category = \core_course_category::get($categoryid, IGNORE_MISSING, true))) {
            $categoryids = array_merge($category->get_parents(), [(int) $category->id]);
        }

        $select = '(ctx.contextid = :courselevel AND ctx.objectid = :courseid)';
        $params = [
            'courselevel' => CONTEXT_COURSE,
            'courseid' => $courseid,
        ];
        if ($categoryids) {
            [$catsql, $catparams] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED, 'cat');
            $select .= " OR (ctx.contextid = :categorylevel AND ctx.objectid {$catsql})";
            $params += ['categorylevel' => CONTEXT_COURSECAT] + $catparams;
        }

        $active = $paused ? '' : ' AND nr.status = 0';
        $ruleids = $DB->get_fieldset_sql(
            "SELECT DISTINCT ctx.ruleid
               FROM {notificationsagent_context} ctx
               JOIN {notificationsagent_rule} nr ON nr.id = ctx.ruleid AND nr.deleted = 0{$active}
              WHERE {$select}",
            $params
        );

        return array_fill_keys(array_map('intval', $ruleids), true);
    }

    /**
     * Conditions of a plugin, in the rules that apply to the course, that name the item by column and by parameters.
     *
     * The delete observers of a calendar event or a group find the conditions through the {@code cmid} column. A
     * restored or older rule can carry a column that names an item of another course while its parameters name
     * something else, and a rule of another course must not be paused, or its owner told this course's name, for
     * an item that is not its own. Only an active rule of the course, whose column and parameters both name the
     * item, is returned.
     *
     * @param string|null $pluginname Condition subplugin name; null for the conditions of every subplugin
     * @param int $courseid Course the deleted item belonged to
     * @param int $objectid The deleted item id
     * @return array Condition rows (id, ruleid, pluginname) keyed by condition id
     */
    public static function conditions_naming(?string $pluginname, int $courseid, int $objectid): array {
        global $DB;

        $courserules = self::rules_applying_to_course($courseid);
        if (!$courserules) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($courserules), SQL_PARAMS_NAMED, 'rule');
        $namesql = $pluginname === null ? '' : 'pluginname = :name AND ';
        $conditions = $DB->get_records_select(
            'notificationsagent_condition',
            "{$namesql}cmid = :cmid AND ruleid {$insql}",
            ($pluginname === null ? [] : ['name' => $pluginname]) + ['cmid' => $objectid] + $inparams,
            '',
            'id, ruleid, parameters, pluginname'
        );

        $named = [];
        foreach ($conditions as $condition) {
            $parameters = json_decode((string) $condition->parameters, true);
            if (is_array($parameters) && (int) ($parameters[notificationplugin::UI_ACTIVITY] ?? 0) === $objectid) {
                $named[$condition->id] = $condition;
            }
        }

        return $named;
    }

    /**
     * The active rules that apply to the course with an action of a plugin that names the item.
     *
     * @param string $pluginname Action subplugin name
     * @param int $courseid Course the deleted item belonged to
     * @param int $objectid The deleted item id
     * @return int[] Rule ids
     */
    public static function rules_with_action_naming(string $pluginname, int $courseid, int $objectid): array {
        global $DB;

        $courserules = self::rules_applying_to_course($courseid);
        if (!$courserules) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($courserules), SQL_PARAMS_NAMED, 'rule');
        $actions = $DB->get_records_select(
            'notificationsagent_action',
            "pluginname = :name AND ruleid {$insql}",
            ['name' => $pluginname] + $inparams,
            '',
            'id, ruleid, parameters'
        );

        $ruleids = [];
        foreach ($actions as $action) {
            $parameters = json_decode((string) $action->parameters, true);
            if (is_array($parameters) && (int) ($parameters[notificationplugin::UI_ACTIVITY] ?? 0) === $objectid) {
                $ruleids[(int) $action->ruleid] = (int) $action->ruleid;
            }
        }

        return array_values($ruleids);
    }

    /**
     * Pause the rule and tell its owner, as the observers that find a missing activity or group do.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course where the rule was found broken
     * @return void
     */
    public static function pause_and_notify(int $ruleid, int $courseid): void {
        self::pause($ruleid);
        helper::broken_rule_notify($courseid, $ruleid);
    }

    /**
     * Pause a rule that lost its group, grouping or recipient, and tell its owner once it is known that the rule stays.
     *
     * A course being deleted takes its own rules with it, and does not break a rule for the other courses it is
     * assigned to: nothing is paused then. {@see notify_broken_rule_task} covers a restore that replaces the contents.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course where the rule was found broken
     * @return void
     */
    public static function pause_and_notify_later(int $ruleid, int $courseid): void {
        global $DB;

        // Read from the table: the course record core passes around may be older than the mark.
        if ($DB->get_field('course', 'deletioninprogress', ['id' => $courseid])) {
            return;
        }
        self::pause($ruleid);
        notify_broken_rule_task::queue($ruleid, $courseid);
    }
}
