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
// Funded by the European Union - Next GenerationEU\".
//
// Produced by the UNIMOODLE University Group: Universities of
// Valladolid, Complutense de Madrid, UPV/EHU, León, Salamanca,
// Illes Balears, Valencia, Rey Juan Carlos, La Laguna, Zaragoza, Málaga,
// Córdoba, Extremadura, Vigo, Las Palmas de Gran Canaria y Burgos.

/**
 * Version details
 *
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request;
use local_notificationsagent\local\rule_eraser;

/**
 * Provider user data class
 *
 * A rule is its creator's data in every course or category it is assigned to, and in the system context
 * once nothing is assigned (a soft-deleted rule keeps its row). The report, launched, triggers and cache
 * rows are their user's data in the course they name. Every finder below reads the same sets the delete
 * methods act on: {@see self::rules_of_users()} and {@see self::COURSE_USER_TABLES}.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string[] Tables keyed by course and user */
    private const COURSE_USER_TABLES = [
        'notificationsagent_report',
        'notificationsagent_launched',
        'notificationsagent_triggers',
        'notificationsagent_cache',
    ];

    /** @var int[] Context levels a rule assignment can name, as stored in notificationsagent_context.contextid */
    private const ASSIGNMENT_LEVELS = [CONTEXT_COURSE, CONTEXT_COURSECAT];

    /**
     * Privacy  notifications agent  provider.
     *
     * @param collection $collection Collection of the plugin
     *
     * @return collection Collection object
     */
    public static function get_metadata(collection $collection): collection {

        $collection->add_database_table(
            'notificationsagent_rule',
            [
                'createdby' => 'privacy:metadata:createdby',
                'createdat' => 'privacy:metadata:createdat',
            ],
            'privacy:metadata:notificationsagentrule'
        );

        $collection->add_database_table(
            'notificationsagent_launched',
            [
                'userid' => 'privacy:metadata:notificationsagent_launched:userid',
                'timesfired' => 'privacy:metadata:notificationsagent_launched:timesfired',
                'timecreated' => 'privacy:metadata:notificationsagent_launched:timecreated',
                'timemodified' => 'privacy:metadata:notificationsagent_launched:timemodified',
            ],
            'privacy:metadata:notificationsagent_launched'
        );

        $collection->add_database_table(
            'notificationsagent_cache',
            [
                'userid' => 'privacy:metadata:notificationsagent_cache:userid',
                'startdate' => 'privacy:metadata:notificationsagent_cache:startdate',
                'cache' => 'privacy:metadata:notificationsagent_cache:cache',
            ],
            'privacy:metadata:notificationsagent_cache'
        );

        $collection->add_database_table(
            'notificationsagent_triggers',
            [
                'userid' => 'privacy:metadata:notificationsagent_triggers:userid',
                'startdate' => 'privacy:metadata:notificationsagent_triggers:startdate',
                'ruleoff' => 'privacy:metadata:notificationsagent_triggers:ruleoff',
            ],
            'privacy:metadata:notificationsagent_triggers'
        );

        $collection->add_database_table(
            'notificationsagent_report',
            [
                'userid' => 'privacy:metadata:userid',
                'courseid' => 'privacy:metadata:courseid',
                'ruleid' => 'privacy:metadata:ruleid',
                'actionid' => 'privacy:metadata:actionid',
                'actiondetail' => 'privacy:metadata:actiondetail',
                'timestamp' => 'privacy:metadata:timestamp',
            ],
            'privacy:metadata:notificationsagentreport'
        );

        return $collection;
    }

    /**
     * Get the list of contexts that contain user information for the specified user.
     *
     * @param int $userid The user to search.
     *
     * @return  contextlist   $contextlist  The contextlist containing the list of contexts used in this plugin.
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        foreach (self::ASSIGNMENT_LEVELS as $level) {
            $sql = "SELECT ctx.id
                      FROM {notificationsagent_rule} nr
                      JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id AND nctx.contextid = :assignmentlevel
                      JOIN {context} ctx ON ctx.instanceid = nctx.objectid AND ctx.contextlevel = :contextlevel
                     WHERE nr.createdby = :userid";
            $contextlist->add_from_sql($sql, ['assignmentlevel' => $level, 'contextlevel' => $level, 'userid' => $userid]);
        }

        if (rule_eraser::unassigned_rules([$userid])) {
            $contextlist->add_system_context();
        }

        foreach (self::COURSE_USER_TABLES as $table) {
            $sql = "SELECT ctx.id
                      FROM {context} ctx
                      JOIN {{$table}} t ON t.courseid = ctx.instanceid AND t.userid = :userid
                     WHERE ctx.contextlevel = :contextcourse";
            $contextlist->add_from_sql($sql, ['userid' => $userid, 'contextcourse' => CONTEXT_COURSE]);
        }

        return $contextlist;
    }

    /**
     * Export all user data for the specified user, in the specified contexts.
     *
     * Each context gets only its own rows: the rules assigned to it and the rows naming its course.
     *
     * @param approved_contextlist $contextlist The approved contexts to export information for.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        if ($contextlist->get_component() != 'local_notificationsagent') {
            return;
        }
        $userid = (int) $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            $ruleids = self::rules_of_users($context, [$userid]);
            if ($ruleids) {
                [$rulesql, $ruleparams] = $DB->get_in_or_equal($ruleids, SQL_PARAMS_NAMED);
                $rules = $DB->get_records_select(
                    'notificationsagent_rule',
                    "id {$rulesql}",
                    $ruleparams,
                    'id',
                    'id, name, description, status, createdat, template, deleted'
                );
                request\writer::with_context($context)->export_data(
                    ['notificationsagent_rule'],
                    (object) ['rules' => array_values($rules)]
                );
            }

            if ($context->contextlevel != CONTEXT_COURSE) {
                continue;
            }
            foreach (self::COURSE_USER_TABLES as $table) {
                $records = $DB->get_records($table, ['userid' => $userid, 'courseid' => $context->instanceid], 'id');
                if ($records) {
                    request\writer::with_context($context)->export_data([$table], (object) ['records' => array_values($records)]);
                }
            }
        }
    }

    /**
     * Delete all data for all users in the specified context.
     *
     * A rule assigned elsewhere too loses only this assignment; one assigned nowhere else is erased.
     *
     * @param \context $context The specific context to delete data for.
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        static::delete_in_context($context, null);
    }

    /**
     * Delete all user data for the specified user, in the specified contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts and user information to delete information for.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        if ($contextlist->get_component() != 'local_notificationsagent') {
            return;
        }
        foreach ($contextlist->get_contexts() as $context) {
            static::delete_in_context($context, [(int) $contextlist->get_user()->id]);
        }
    }

    /**
     * Get the list of users who have data within a context.
     *
     * @param userlist $userlist The userlist containing the list of users who have data in this context/plugin combination.
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();

        if ($context instanceof \context_system) {
            $sql = "SELECT nr.createdby
                      FROM {notificationsagent_rule} nr
                 LEFT JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
                     WHERE nctx.id IS NULL";
            $userlist->add_from_sql('createdby', $sql, []);
            return;
        }

        if (!in_array($context->contextlevel, self::ASSIGNMENT_LEVELS)) {
            return;
        }

        $sql = "SELECT nr.createdby
                  FROM {notificationsagent_rule} nr
                  JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
                 WHERE nctx.contextid = :assignmentlevel
                   AND nctx.objectid = :objectid";
        $userlist->add_from_sql(
            'createdby',
            $sql,
            ['assignmentlevel' => $context->contextlevel, 'objectid' => $context->instanceid]
        );

        if ($context->contextlevel == CONTEXT_COURSE) {
            foreach (self::COURSE_USER_TABLES as $table) {
                // Generic rows carry notificationsagent::GENERIC_USERID (-1), which is nobody's: add_from_sql() joins
                // {user} and drops it already, so this filter is a floor.
                $sql = "SELECT userid FROM {{$table}} WHERE courseid = :courseid AND userid > 0";
                $userlist->add_from_sql('userid', $sql, ['courseid' => $context->instanceid]);
            }
        }
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param approved_userlist $userlist The approved context and user information to delete information for.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        $userids = array_map('intval', $userlist->get_userids());
        if ($userids) {
            static::delete_in_context($userlist->get_context(), $userids);
        }
    }

    /**
     * Delete the data of some users, or of everybody, in one context.
     *
     * @param \context $context Course, category or system context
     * @param int[]|null $userids Users whose data goes; null for everybody
     * @return void
     */
    protected static function delete_in_context(\context $context, ?array $userids): void {
        global $DB;

        if ($context instanceof \context_system) {
            rule_eraser::erase_unassigned_rules($userids);
            return;
        }

        if (!in_array($context->contextlevel, self::ASSIGNMENT_LEVELS)) {
            return;
        }

        if ($context->contextlevel == CONTEXT_COURSE) {
            $select = 'courseid = :courseid';
            $params = ['courseid' => $context->instanceid];
            if ($userids !== null) {
                [$usersql, $userparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
                $select .= " AND userid {$usersql}";
                $params += $userparams;
            }
            $launchedrules = $DB->get_fieldset_select('notificationsagent_launched', 'DISTINCT ruleid', $select, $params);
            foreach (self::COURSE_USER_TABLES as $table) {
                $DB->delete_records_select($table, $select, $params);
            }
            if ($launchedrules) {
                \cache::make('local_notificationsagent', 'launched')->delete_many(array_map('intval', $launchedrules));
            }
        }

        rule_eraser::detach_context($context->contextlevel, $context->instanceid, $userids);
    }

    /**
     * Rules the users created that live in the context: assigned to the course or category, or assigned
     * nowhere for the system context.
     *
     * @param \context $context Course, category or system context
     * @param int[] $userids Creators
     * @return int[] Rule ids
     */
    protected static function rules_of_users(\context $context, array $userids): array {
        if ($context instanceof \context_system) {
            return rule_eraser::unassigned_rules($userids);
        }
        if (!in_array($context->contextlevel, self::ASSIGNMENT_LEVELS)) {
            return [];
        }

        return rule_eraser::rules_in_context($context->contextlevel, $context->instanceid, $userids);
    }
}
