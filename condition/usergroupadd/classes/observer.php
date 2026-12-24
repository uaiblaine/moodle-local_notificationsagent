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
 * @package    notificationscondition_usergroupadd
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_notificationsagent\evaluationcontext;
use local_notificationsagent\local\broken_rule;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\rule;
use notificationscondition_usergroupadd\usergroupadd;

/**
 * Event handler for usergroupadd subplugin.
 */
class notificationscondition_usergroupadd_observer {
    /**
     * Triggered when 'group_member_added' event is triggered.
     *
     * @param \core\event\group_member_added $event
     */
    public static function group_member_added(\core\event\group_member_added $event) {
        self::membership_changed($event);
    }

    /**
     * A member who leaves a group no longer meets a condition on it, nor its exception.
     *
     * @param \core\event\group_member_removed $event
     */
    public static function group_member_removed(\core\event\group_member_removed $event) {
        self::membership_changed($event);
    }

    /**
     * Schedule the rules on a group again for the user who joined or left it.
     *
     * @param \core\event\base $event The membership event
     */
    private static function membership_changed(\core\event\base $event) {
        $pluginname = usergroupadd::NAME;
        // Bypass the event handler if the plugin is disabled.
        if (!local_notificationsagent\plugininfo\notificationscondition::is_plugin_enabled($pluginname)) {
            return;
        }
        $courseid = $event->courseid;
        $userid = $event->relateduserid;
        $groupid = $event->objectid;

        $conditions = notificationsagent::get_conditions_by_cm($pluginname, $courseid, $groupid);
        foreach ($conditions as $condition) {
            $subplugin = new usergroupadd($condition->ruleid, $condition->id);
            $context = new evaluationcontext();
            $context->set_params($subplugin->get_parameters());
            $context->set_complementary($subplugin->get_iscomplementary());
            $context->set_timeaccess($event->timecreated);
            $context->set_courseid($courseid);
            $context->set_userid($userid);

            notificationsagent::generate_cache_triggers($subplugin, $context);
        }
    }

    /**
     * Triggered when 'group_deleted' event is triggered.
     *
     * @param \core\event\group_deleted $event
     */
    public static function group_deleted(\core\event\group_deleted $event) {
        $objectid = (int) $event->objectid;
        $courseid = (int) $event->courseid;

        $broken = [];
        foreach (broken_rule::conditions_naming(usergroupadd::NAME, $courseid, $objectid) as $data) {
            if (isset($broken[$data->ruleid])) {
                continue;
            }
            $subplugin = new usergroupadd($data->ruleid, $data->id);
            if (!$subplugin->validation($courseid)) {
                $broken[$data->ruleid] = true;
                broken_rule::pause_and_notify_later((int) $data->ruleid, $courseid);
            }
        }
    }
}
