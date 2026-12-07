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
 * @category   external
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\external;

use external_api;
use external_function_parameters;
use external_value;
use external_warnings;
use external_single_structure;
use local_notificationsagent\rule;

defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/local/notificationsagent/externalcompatibility.php');

/**
 * Rule external API for approving the rule's sharing.
 *
 */
class share_rule_all extends external_api {
    /**
     * Define parameters for external function.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
                'ruleid' => new external_value(PARAM_INT, 'The rule ID', VALUE_REQUIRED),
        ]);
    }

    /**
     * Return a list of the required fields
     *
     * @param int $ruleid The rule ID
     *
     * @return array
     */
    public static function execute(int $ruleid) {
        [
                'ruleid' => $ruleid,
        ]
                = self::validate_parameters(self::execute_parameters(), [
                'ruleid' => $ruleid,
        ]);

        $result = ['warnings' => []];

        $context = rule::get_rule_course_context($ruleid);
        try {
            if ($context) {
                try {
                    self::validate_context($context);
                } catch (\require_login_exception $e) {
                    // A course the caller cannot enter reads as a refusal, like a missing rule.
                    $context = null;
                }
            }
            $instance = rule::require_manage_allowed(
                $context,
                $ruleid,
                'local/notificationsagent:shareruleall',
                rule::EFFECT_REVIEW_SHARE
            );
            if (!$instance->get_template()) {
                throw new \moodle_exception('isnotrule', 'local_notificationsagent');
            }
            // The copy is a site template: the same decision as every other door that creates one.
            rule::require_create_allowed(\context_course::instance((int) SITEID), rule::TEMPLATE_TYPE);
            $instance->clone($instance->get_id());
        } catch (\moodle_exception $e) {
            $result['warnings'][] = [
                    'item' => 'local_notificationsagent',
                    'itemid' => $ruleid,
                    'warningcode' => $e->errorcode,
                    'message' => $e->getMessage(),
            ];
        }

        return $result;
    }

    /**
     * Describes the data returned from the external function.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure(
            [
                        'warnings' => new external_warnings(),
                ]
        );
    }
}
