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

use local_notificationsagent\form\import_form;
use local_notificationsagent\rule;

require(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
require_sesskey();
$context = context_course::instance($course->id);
rule::require_use_allowed($context);
require_capability('local/notificationsagent:importrule', $context);

// Only a complete upload is read: an oversized or partial one has no readable temporary file.
if (!isset($_FILES['userfile']) || $_FILES['userfile']['error'] !== UPLOAD_ERR_OK) {
    $message = get_string('no_file_selected', 'local_notificationsagent');
    echo \core\notification::error($message);
} else {
    // The size is checked before the content is read; only the export format is accepted: it goes through the
    // same checks as the import form, so nothing in the file decides the owner, the template flag or a raw row.
    try {
        $data = import_form::read_import_file($_FILES['userfile']['tmp_name']);
        if ($data === null || mime_content_type($_FILES['userfile']['tmp_name']) !== 'application/json') {
            $message = get_string('no_json_file', 'local_notificationsagent');
            echo \core\notification::error($message);
        } else {
            import_form::import_rule($data, (int) $course->id);
        }
    } catch (moodle_exception $e) {
        if ($e->errorcode !== 'import_toolarge') {
            throw $e;
        }
        echo \core\notification::error(get_string('import_toolarge', 'local_notificationsagent'));
    }
}

redirect(new moodle_url('/local/notificationsagent/index.php', ['courseid' => $course->id]));
