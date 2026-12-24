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
 * @package    notificationscondition_ac
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_notificationsagent\local\broken_rule;
use local_notificationsagent\rule;
use notificationscondition_ac\ac;

/**
 * Event handler for ac subplugin.
 */
class notificationscondition_ac_observer {
    /**
     * Triggered when 'group_deleted' event is triggered.
     *
     * @param \core\event\group_deleted $event
     */
    public static function group_deleted(\core\event\group_deleted $event) {
        self::pause_rules_using('group', (int) $event->objectid, (int) $event->courseid);
    }

    /**
     * Triggered when 'grouping_deleted' event is triggered.
     *
     * @param \core\event\grouping_deleted $event
     */
    public static function grouping_deleted(\core\event\grouping_deleted $event) {
        self::pause_rules_using('grouping', (int) $event->objectid, (int) $event->courseid);
    }

    /**
     * Pause, and tell the owner of, each active rule of the course whose availability tree names the deleted item.
     *
     * A rule of another course names groups this course does not have, and a rule that never named the item is not
     * broken by its deletion, so neither is validated here; a paused or deleted rule is not told again.
     *
     * @param string $type The availability condition type, 'group' or 'grouping'.
     * @param int $objectid The deleted group or grouping id.
     * @param int $courseid The course the item belonged to.
     * @return void
     */
    private static function pause_rules_using(string $type, int $objectid, int $courseid): void {
        global $DB;

        // Bypass the event handler if the plugin is disabled.
        if (!local_notificationsagent\plugininfo\notificationscondition::is_plugin_enabled(ac::NAME)) {
            return;
        }

        $courserules = broken_rule::rules_applying_to_course($courseid);
        if (!$courserules) {
            return;
        }

        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($courserules), SQL_PARAMS_NAMED, 'rule');
        $conditions = $DB->get_records_select(
            'notificationsagent_condition',
            "pluginname = :name AND ruleid {$insql}",
            ['name' => ac::NAME] + $inparams,
            '',
            'id, ruleid, parameters'
        );

        $broken = [];
        foreach ($conditions as $condition) {
            $tree = json_decode($condition->parameters ?? '');
            if (isset($broken[$condition->ruleid]) || !self::names_item($tree, $type, $objectid)) {
                continue;
            }
            $subplugin = new ac($condition->ruleid, $condition->id);
            if (!$subplugin->validation($courseid)) {
                $broken[$condition->ruleid] = true;
                broken_rule::pause_and_notify_later((int) $condition->ruleid, $courseid);
            }
        }
    }

    /**
     * Whether an availability tree has a condition of the type naming the id, at any depth.
     *
     * @param mixed $node A decoded tree or a node of it.
     * @param string $type The condition type.
     * @param int $objectid The id.
     * @return bool
     */
    private static function names_item($node, string $type, int $objectid): bool {
        if (!is_object($node)) {
            return false;
        }
        if (($node->type ?? null) === $type && isset($node->id) && (int) $node->id === $objectid) {
            return true;
        }
        foreach (is_array($node->c ?? null) ? $node->c : [] as $child) {
            if (self::names_item($child, $type, $objectid)) {
                return true;
            }
        }

        return false;
    }
}
