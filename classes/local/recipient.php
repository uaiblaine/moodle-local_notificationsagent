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
 * The person an action is addressed to, read from the JSON the action and its report rows are stored as.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\local;

use core_reportbuilder\local\helpers\database;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\rule;

/**
 * Finds and forgets the person a rule's action names as its recipient.
 *
 * An action keeps the recipient in its parameters, and each row of the report keeps the parameters as they were sent, so
 * the row itself says whom the message was for, whatever became of the action. Both are written by json_encode(), where
 * a quote inside a text is always escaped: the bare key can be nothing but the recipient's.
 */
final class recipient {
    /**
     * SQL for the rows whose stored JSON addresses this user.
     *
     * The placeholders carry the prefix the report builder asks for, and serve any other query as well.
     *
     * @param string $field Column with the JSON
     * @param int $userid The user
     * @return array The condition and its parameters
     */
    public static function sql_is(string $field, int $userid): array {
        global $DB;

        $key = '"' . notificationplugin::UI_USER . '":';
        $likes = [];
        $params = [];
        // The id is a string when it comes from the form and a number when it comes from a restore.
        foreach ([$key . '"' . $userid . '"', $key . $userid . ',', $key . $userid . '}'] as $text) {
            $name = database::generate_param_name();
            $likes[] = $DB->sql_like($field, ':' . $name);
            $params[$name] = '%' . $DB->sql_like_escape($text) . '%';
        }

        return ['(' . implode(' OR ', $likes) . ')', $params];
    }

    /**
     * SQL for the rows whose stored JSON addresses somebody, and not this user.
     *
     * @param string $field Column with the JSON
     * @param int $userid The user
     * @return array The condition and its parameters
     */
    public static function sql_is_another(string $field, int $userid): array {
        global $DB;

        $field = "COALESCE({$field}, '')";
        [$issql, $params] = self::sql_is($field, $userid);
        $name = database::generate_param_name();
        $params[$name] = '%' . $DB->sql_like_escape('"' . notificationplugin::UI_USER . '":') . '%';

        return ['(' . $DB->sql_like($field, ':' . $name) . " AND NOT {$issql})", $params];
    }

    /**
     * The actions of some rules that address somebody.
     *
     * @param int[] $ruleids Rule ids
     * @return array Action rows (id, ruleid, pluginname, parameters) with the recipient's id as recipientid, keyed by id
     */
    public static function actions_of_rules(array $ruleids): array {
        global $DB;

        $actions = [];
        foreach (array_chunk($ruleids, 1000) as $chunk) {
            [$rulesql, $params] = $DB->get_in_or_equal($chunk);
            $rows = $DB->get_records_select(
                'notificationsagent_action',
                "ruleid {$rulesql}",
                $params,
                'id',
                'id, ruleid, pluginname, parameters'
            );
            foreach ($rows as $row) {
                $row->recipientid = (int) (json_decode((string) $row->parameters)->{notificationplugin::UI_USER} ?? 0);
                if ($row->recipientid > 0) {
                    $actions[(int) $row->id] = $row;
                }
            }
        }

        return $actions;
    }

    /**
     * Ids of the rules with an action that addresses the user.
     *
     * @param int $userid The user
     * @return int[]
     */
    public static function rules_addressing(int $userid): array {
        global $DB;

        [$issql, $params] = self::sql_is('parameters', $userid);

        return array_map('intval', $DB->get_fieldset_select('notificationsagent_action', 'DISTINCT ruleid', $issql, $params));
    }

    /**
     * Leave the actions of some rules that address these users with nobody to write to.
     *
     * The action stays, as a restore leaves one whose recipient it did not bring: the rule shows as broken until
     * somebody chooses another person. A rule of one course is paused and its owner told; one of several courses, or
     * of a category, goes on with its other actions, because what is erased in one course must not stop it in the rest.
     *
     * @param int[] $userids The users
     * @param int[] $ruleids The rules
     * @return void
     */
    public static function forget(array $userids, array $ruleids): void {
        global $DB;

        $userids = array_map('intval', $userids);
        $paused = [];
        foreach (self::actions_of_rules($ruleids) as $action) {
            if (!in_array($action->recipientid, $userids, true)) {
                continue;
            }
            $parameters = json_decode($action->parameters);
            $parameters->{notificationplugin::UI_USER} = 0;
            $DB->set_field('notificationsagent_action', 'parameters', json_encode($parameters), ['id' => $action->id]);

            $ruleid = (int) $action->ruleid;
            if (isset($paused[$ruleid])) {
                continue;
            }
            $paused[$ruleid] = true;
            $courseid = (int) (rule::create_instance($ruleid)?->get_default_context() ?? 0);
            if (
                $courseid !== (int) SITEID
                && broken_rule::is_single_course_rule($ruleid, $courseid)
                && $DB->record_exists('notificationsagent_rule', ['id' => $ruleid, 'status' => rule::RESUME_RULE])
            ) {
                broken_rule::pause_and_notify_later($ruleid, $courseid);
            }
        }
    }
}
