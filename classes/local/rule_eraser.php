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
 * Removal of rules and of the rows keyed by a user, for the privacy API and the deletion events.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\local;

use local_notificationsagent\notificationsagent;

/**
 * Erases rules whole and detaches them from one course or category.
 *
 * A rule lives in every context it has a `notificationsagent_context` row for (a site template also
 * keeps its default row on the site course), so removing it from one course or category only removes
 * that assignment and that course's rows; the rule itself, with its conditions, actions and every row
 * that names it, goes only when its last assignment goes. Children are deleted before the rule row,
 * so a run that fails halfway leaves the rule findable and a second run finishes the job.
 * {@see \local_notificationsagent\rule::before_delete()} calls {@see self::erase_rules()}, so a rule a user
 * deletes and a rule the privacy API or a course deletion removes leave the same tables empty.
 */
final class rule_eraser {
    /** @var string[] Tables of the plugin keyed by rule, course and user */
    private const COURSE_ROWS = [
        'notificationsagent_report',
        'notificationsagent_launched',
        'notificationsagent_triggers',
    ];

    /** @var string[] Subplugin tables keyed by user; a subplugin may be uninstalled, so each is checked first */
    private const SUBPLUGIN_USER_ROWS = [
        'notificationsagent_bootstrap',
        'notificationsagent_cmview',
        'notificationsagent_crseview',
    ];

    /**
     * Remove one course or category assignment of the rules that have it, and erase the rules left with none.
     *
     * @param int $contextlevel CONTEXT_COURSE or CONTEXT_COURSECAT, as stored in notificationsagent_context.contextid
     * @param int $objectid Course or category id
     * @param int[]|null $createdby Only the rules these users created; null for every rule
     * @param int[]|null $only Only these rules among them (a restore passes the ones it replaces); null for all
     * @return int[] Ids of the rules erased whole
     */
    public static function detach_context(int $contextlevel, int $objectid, ?array $createdby = null, ?array $only = null): array {
        global $DB;

        $ruleids = self::rules_in_context($contextlevel, $objectid, $createdby);
        if ($only !== null) {
            $ruleids = array_values(array_intersect($ruleids, array_map('intval', $only)));
        }
        if (!$ruleids) {
            return [];
        }

        [$rulesql, $ruleparams] = $DB->get_in_or_equal($ruleids, SQL_PARAMS_NAMED, 'rule');
        if ($contextlevel == CONTEXT_COURSE) {
            // Course deletion has emptied these already; a restore that deletes the course's contents and an erasure
            // of one creator's rules have not, and a rule they detach keeps its other courses' rows.
            $courseparams = ['courseid' => $objectid] + $ruleparams;
            foreach (self::COURSE_ROWS as $table) {
                $DB->delete_records_select($table, "courseid = :courseid AND ruleid {$rulesql}", $courseparams);
            }
            self::delete_cache_rows($ruleids, $objectid);
        }
        $DB->delete_records_select(
            'notificationsagent_context',
            "contextid = :contextlevel AND objectid = :objectid AND ruleid {$rulesql}",
            ['contextlevel' => $contextlevel, 'objectid' => $objectid] + $ruleparams
        );

        $stillassigned = $DB->get_fieldset_select(
            'notificationsagent_context',
            'DISTINCT ruleid',
            "ruleid {$rulesql}",
            $ruleparams
        );
        $erased = array_values(array_diff($ruleids, array_map('intval', $stillassigned)));
        self::erase_rules($erased);

        \cache::make('local_notificationsagent', 'launched')->delete_many($ruleids);
        notificationsagent::invalidate_conditions_cache();

        return $erased;
    }

    /**
     * Erase the rules no course or category is assigned to any more (soft-deleted ones among them).
     *
     * @param int[]|null $createdby Only the rules these users created; null for every such rule
     * @return int[] Ids of the rules erased
     */
    public static function erase_unassigned_rules(?array $createdby = null): array {
        $ruleids = self::unassigned_rules($createdby);
        self::erase_rules($ruleids);

        return $ruleids;
    }

    /**
     * Ids of the rules no course or category is assigned to.
     *
     * @param int[]|null $createdby Only the rules these users created; null for every such rule
     * @return int[]
     */
    public static function unassigned_rules(?array $createdby = null): array {
        global $DB;

        $sql = 'SELECT nr.id
                  FROM {notificationsagent_rule} nr
             LEFT JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
                 WHERE nctx.id IS NULL';
        $params = [];
        if ($createdby !== null) {
            if (!$createdby) {
                return [];
            }
            [$usersql, $params] = $DB->get_in_or_equal($createdby, SQL_PARAMS_NAMED, 'creator');
            $sql .= " AND nr.createdby {$usersql}";
        }

        return array_map('intval', $DB->get_fieldset_sql($sql, $params));
    }

    /**
     * Erase rules whole: every row that names them, their conditions, actions and assignments, then the rule.
     *
     * @param int[] $ruleids Rule ids
     * @return void
     */
    public static function erase_rules(array $ruleids): void {
        global $DB;

        if (!$ruleids) {
            return;
        }

        [$rulesql, $ruleparams] = $DB->get_in_or_equal($ruleids, SQL_PARAMS_NAMED, 'rule');
        self::delete_cache_rows($ruleids, null);
        foreach (self::COURSE_ROWS as $table) {
            $DB->delete_records_select($table, "ruleid {$rulesql}", $ruleparams);
        }
        $DB->delete_records_select('notificationsagent_condition', "ruleid {$rulesql}", $ruleparams);
        $DB->delete_records_select('notificationsagent_action', "ruleid {$rulesql}", $ruleparams);
        $DB->delete_records_select('notificationsagent_context', "ruleid {$rulesql}", $ruleparams);
        $DB->delete_records_select('notificationsagent_rule', "id {$rulesql}", $ruleparams);

        \cache::make('local_notificationsagent', 'launched')->delete_many($ruleids);
        notificationsagent::invalidate_conditions_cache();
    }

    /**
     * Delete the rows a deleted user leaves in the plugin's and its subplugins' tables.
     *
     * Rules the user created stay: a course's rules are the course's, and the privacy API erases them
     * when the person asks.
     *
     * @param int $userid User id
     * @return void
     */
    public static function delete_user_rows(int $userid): void {
        global $DB;

        $ruleids = $DB->get_fieldset_select('notificationsagent_launched', 'DISTINCT ruleid', 'userid = ?', [$userid]);
        foreach (self::COURSE_ROWS as $table) {
            $DB->delete_records($table, ['userid' => $userid]);
        }
        $DB->delete_records('notificationsagent_cache', ['userid' => $userid]);

        $dbman = $DB->get_manager();
        foreach (self::SUBPLUGIN_USER_ROWS as $table) {
            if ($dbman->table_exists($table)) {
                $DB->delete_records($table, ['userid' => $userid]);
            }
        }

        if ($ruleids) {
            \cache::make('local_notificationsagent', 'launched')->delete_many(array_map('intval', $ruleids));
        }
    }

    /**
     * Rules with an assignment row for the course or category.
     *
     * @param int $contextlevel CONTEXT_COURSE or CONTEXT_COURSECAT
     * @param int $objectid Course or category id
     * @param int[]|null $createdby Only the rules these users created; null for every rule
     * @return int[]
     */
    public static function rules_in_context(int $contextlevel, int $objectid, ?array $createdby = null): array {
        global $DB;

        $sql = 'SELECT DISTINCT nctx.ruleid
                  FROM {notificationsagent_context} nctx
                  JOIN {notificationsagent_rule} nr ON nr.id = nctx.ruleid
                 WHERE nctx.contextid = :contextlevel
                   AND nctx.objectid = :objectid';
        $params = ['contextlevel' => $contextlevel, 'objectid' => $objectid];
        if ($createdby !== null) {
            if (!$createdby) {
                return [];
            }
            [$usersql, $userparams] = $DB->get_in_or_equal($createdby, SQL_PARAMS_NAMED, 'creator');
            $sql .= " AND nr.createdby {$usersql}";
            $params += $userparams;
        }

        return array_map('intval', $DB->get_fieldset_sql($sql, $params));
    }

    /**
     * Delete the evaluation cache rows of the rules' conditions, in one course or in all.
     *
     * @param int[] $ruleids Rule ids
     * @param int|null $courseid Course id, or null for every course
     * @return void
     */
    private static function delete_cache_rows(array $ruleids, ?int $courseid): void {
        global $DB;

        [$rulesql, $ruleparams] = $DB->get_in_or_equal($ruleids, SQL_PARAMS_NAMED, 'rule');
        $conditionids = $DB->get_fieldset_select('notificationsagent_condition', 'id', "ruleid {$rulesql}", $ruleparams);
        if (!$conditionids) {
            return;
        }
        [$conditionsql, $params] = $DB->get_in_or_equal($conditionids, SQL_PARAMS_NAMED, 'condition');
        $select = "conditionid {$conditionsql}";
        if ($courseid !== null) {
            $select .= ' AND courseid = :courseid';
            $params['courseid'] = $courseid;
        }
        $DB->delete_records_select('notificationsagent_cache', $select, $params);
    }
}
