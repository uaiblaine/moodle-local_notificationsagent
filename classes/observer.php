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
 * Version details
 *
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core\event\config_log_created;
use core\event\course_category_deleted;
use core\event\course_deleted;
use core\event\course_module_deleted;
use core\event\user_deleted;
use local_notificationsagent\local\broken_rule;
use local_notificationsagent\local\rule_eraser;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use notificationscondition_ac\ac;

/**
 * Observer for the notificationscondition_sessionstart plugin.
 */
class local_notificationsagent_observer {
    /**
     * A function to handle the course_module_deleted event.
     *
     * @param course_module_deleted $event The course module event object
     */
    public static function course_module_deleted(course_module_deleted $event) {
        global $DB;

        $cmid = (int) $event->contextinstanceid;
        $courseid = (int) $event->courseid;
        $broken = [];

        // Core triggers the event before it drops the module from the course cache; validation reads that
        // cache, so it is dropped first here, as core does next.
        course_modinfo::purge_course_module_cache($courseid, $cmid);
        rebuild_course_cache($courseid, false, true);

        // A condition on the deleted module, and the availability conditions of the rules that apply to its
        // course: an 'ac' condition of another course reads modules and grade items this course does not have.
        $sql = 'SELECT mnc.id, mnc.ruleid AS ruleid, mnc.pluginname, mnc.cmid
                  FROM {notificationsagent_condition} mnc
                  JOIN {notificationsagent_rule} nr ON nr.id = mnc.ruleid AND nr.deleted = 0 AND nr.status = :active
                 WHERE (mnc.cmid = :cmid) OR (pluginname = :acname)';
        $dataobj = $DB->get_records_sql($sql, [
                'active' => rule::RESUME_RULE,
                'cmid' => $cmid,
                'acname' => ac::NAME,
        ]);
        $courserules = null;
        foreach ($dataobj as $data) {
            if ((int) $data->cmid !== $cmid) {
                $courserules ??= self::rules_applying_to_course($courseid);
                if (!isset($courserules[(int) $data->ruleid])) {
                    continue;
                }
            }
            if (isset($broken[$data->ruleid])) {
                continue;
            }
            $subplugin = notificationplugin::create_instance(
                $data->id,
                notificationplugin::TYPE_CONDITION,
                $data->pluginname,
                $data->ruleid
            );
            if (!$subplugin->validation($courseid)) {
                $broken[$data->ruleid] = true;
            }
        }

        // An action that posts to or names the deleted module keeps its id only in its parameters.
        $actions = $DB->get_records_sql(
            'SELECT na.id, na.ruleid, na.parameters
               FROM {notificationsagent_action} na
               JOIN {notificationsagent_rule} nr ON nr.id = na.ruleid AND nr.deleted = 0 AND nr.status = :active
              WHERE ' . $DB->sql_like('na.parameters', ':cmidlike'),
            ['active' => rule::RESUME_RULE, 'cmidlike' => '%' . $DB->sql_like_escape((string) $cmid) . '%']
        );
        foreach ($actions as $action) {
            $parameters = json_decode($action->parameters ?? '', true);
            if (is_array($parameters) && (int) ($parameters[notificationplugin::UI_ACTIVITY] ?? 0) === $cmid) {
                $broken[$action->ruleid] = true;
            }
        }

        foreach (array_keys($broken) as $ruleid) {
            broken_rule::pause_and_notify((int) $ruleid, $courseid);
        }

        if ($DB->get_manager()->table_exists('notificationsagent_cmview')) {
            $DB->delete_records('notificationsagent_cmview', ['idactivity' => $cmid]);
        }
    }

    /**
     * Rules assigned to the course, directly or through its category or a parent category.
     *
     * @param int $courseid Course id
     * @return array Rule ids as keys
     */
    private static function rules_applying_to_course(int $courseid): array {
        global $DB;

        $categoryids = [];
        $categoryid = $DB->get_field('course', 'category', ['id' => $courseid]);
        if ($categoryid && ($category = core_course_category::get($categoryid, IGNORE_MISSING, true))) {
            $categoryids = array_merge($category->get_parents(), [(int) $category->id]);
        }

        $select = '(contextid = :courselevel AND objectid = :courseid)';
        $params = ['courselevel' => CONTEXT_COURSE, 'courseid' => $courseid];
        if ($categoryids) {
            [$catsql, $catparams] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED, 'cat');
            $select .= " OR (contextid = :categorylevel AND objectid {$catsql})";
            $params += ['categorylevel' => CONTEXT_COURSECAT] + $catparams;
        }

        return array_fill_keys(
            array_map('intval', $DB->get_fieldset_select('notificationsagent_context', 'DISTINCT ruleid', $select, $params)),
            true
        );
    }

    /**
     * A function to handle the config_log_created event.
     *
     * @param config_log_created $event The course module event object
     */
    public static function config_log_created(config_log_created $event) {
        $modifieditem = $event->other['plugin'];
        $notificationscondition = preg_filter(
            '/^/',
            'notificationscondition_',
            array_keys(core_plugin_manager::instance()->get_installed_plugins('notificationscondition'))
        );
        $notificationsaction = preg_filter(
            '/^/',
            'notificationsaction_',
            array_keys(core_plugin_manager::instance()->get_installed_plugins('notificationsaction'))
        );
        if (in_array($modifieditem, $notificationscondition, false) || in_array($modifieditem, $notificationsaction, false)) {
            \cache::make('local_notificationsagent', notificationplugin::TYPE_CONDITION)->purge();
            \cache::make('local_notificationsagent', notificationplugin::TYPE_ACTION)->purge();
        }
    }

    /**
     *  Function for course deleted listener
     *  Delete all reports records from a course when a course delete event is triggered
     *
     * @param course_deleted $event
     *
     * @return void
     */
    public static function course_deleted(course_deleted $event) {
        notificationsagent::delete_all_by_course($event->courseid);
    }

    /**
     * Delete the rows a deleted user leaves behind: history, counts, triggers and caches.
     *
     * @param user_deleted $event
     * @return void
     */
    public static function user_deleted(user_deleted $event) {
        rule_eraser::delete_user_rows((int) $event->objectid);
    }

    /**
     * Drop the assignments to a deleted category, and erase the rules left with none.
     *
     * @param course_category_deleted $event
     * @return void
     */
    public static function course_category_deleted(course_category_deleted $event) {
        rule_eraser::detach_context(CONTEXT_COURSECAT, (int) $event->objectid);
    }
}
