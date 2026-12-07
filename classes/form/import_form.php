<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Version details
 *
 * @package    local_notificationsagent
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\form;

use context;
use moodle_exception;
use moodle_url;
use core_form\dynamic_form;
use local_notificationsagent\rule;
use notificationscondition_ac\custominfo;

/**
 * Import modal form
 */
class import_form extends dynamic_form {
    /**
     * Process the form submission
     *
     * @return array
     * @throws moodle_exception
     */
    public function process_dynamic_submission(): array {
        $context = $this->get_context_for_dynamic_submission();
        $courseid = (int) $context->instanceid;

        // Read json file.
        $filepath = $this->save_temp_file('importfile');
        $data = json_decode((string) file_get_contents($filepath), true);
        self::import_rule(is_array($data) ? $data : [], $courseid);

        $returnurl = new moodle_url('/local/notificationsagent/index.php', [
            'courseid' => $courseid,
            'statusmsg' => 'import_success',
        ]);
        return [
            'result' => true,
            'url' => $returnurl->out(false),
        ];
    }

    /**
     * Imports a rule exported by exportrule.php into a course, as the current user.
     *
     * An import sets every value of the editing form, so it makes the form's checks: the user may
     * create a rule in the course ({@see rule::require_create_allowed()}), the template flag comes
     * from their rights (a template on the site course only), the owner is the importer
     * (rule::create()), the rule has a non-empty title (the form's required rule), a firing count
     * within the bounds editrule_form::validation() enforces, a runtime when it fires more than once
     * (rule::runtime_missing(), the form's own check), at least one action and one condition (or
     * availability condition), and every condition and action goes through the checks of a save
     * from the form (rule::save_form()). Shared by this form and importrule.php.
     *
     * @param array $data Decoded export.
     * @param int $courseid Course the rule is imported into.
     * @return rule The new rule.
     * @throws moodle_exception
     */
    public static function import_rule(array $data, int $courseid): rule {
        $context = \context_course::instance($courseid);
        $type = $courseid === (int) SITEID && (int) ($data['type'] ?? rule::RULE_TYPE) === rule::TEMPLATE_TYPE
            ? rule::TEMPLATE_TYPE
            : rule::RULE_TYPE;
        rule::require_create_allowed($context, $type);

        // The title is cleaned as PARAM_TEXT by sanitise_import_data(), its one rule; a title that is not a
        // string (an array in the file) is empty, which the check below refuses.
        self::sanitise_import_data($data);
        $data['title'] = is_string($data['title'] ?? null) ? $data['title'] : '';
        $jsonfields = [editrule_form::FORM_JSON_CONDITION, editrule_form::FORM_JSON_EXCEPTION, editrule_form::FORM_JSON_ACTION];
        foreach ($jsonfields as $key) {
            $data[$key] = is_string($data[$key] ?? null) ? $data[$key] : '[]';
        }
        $timesfired = $data['timesfired'] ?? rule::MINIMUM_EXECUTION;
        $actions = json_decode($data[editrule_form::FORM_JSON_ACTION], true);
        $conditions = json_decode($data[editrule_form::FORM_JSON_CONDITION], true);
        $ac = $data[editrule_form::FORM_JSON_AC] ?? '';
        $hasac = is_string($ac) && class_exists(custominfo::class) && !custominfo::is_empty($ac);
        if (
            trim($data['title']) === ''
            || !is_numeric($timesfired)
            || $timesfired < rule::MINIMUM_EXECUTION
            || $timesfired > rule::MAXIMUM_EXECUTION
            || rule::runtime_missing($timesfired, $data['runtime_group'] ?? [])
            || empty($actions)
            || (empty($conditions) && !$hasac)
        ) {
            throw new moodle_exception('import_error', 'local_notificationsagent');
        }

        $object = self::array_to_object($data, 0);
        $object->courseid = $courseid;
        $object->type = $type;
        $rule = new rule(null, $type);
        $rule->save_form($object);

        return $rule;
    }

    /**
     * Cleans the imported values to the type the editing form declares for them, keeping the serialised JSON fields.
     *
     * Values are held as the form stores them and escaped once at each output, so nothing is decoded
     * here: an entity the exporter wrote stays an entity ({@see notificationactionplugin} splits a message
     * on its escaped page break marker). Editor values are arrays of text and format and are cleaned as
     * HTML; plain strings are cleaned as PARAM_TEXT; the runtime parts are integers.
     *
     * @param array $data Imported rule data
     */
    private static function sanitise_import_data(array &$data): void {
        $skipkeys = [
            editrule_form::FORM_JSON_AC,
            editrule_form::FORM_JSON_CONDITION,
            editrule_form::FORM_JSON_EXCEPTION,
            editrule_form::FORM_JSON_ACTION,
        ];
        $integerkeys = ['runtime_days', 'runtime_hours', 'runtime_minutes'];

        if (isset($data['text'], $data['format']) && is_string($data['text']) && !is_array($data['format'])) {
            $data['format'] = clean_param($data['format'], PARAM_INT);
            $data['text'] = clean_text($data['text'], (int) $data['format']);
            return;
        }

        foreach ($data as $key => &$value) {
            if (is_array($value)) {
                self::sanitise_import_data($value);
                continue;
            }

            if (!is_string($value) || in_array($key, $skipkeys, true)) {
                continue;
            }

            $value = in_array($key, $integerkeys, true)
                ? (string) clean_param($value, PARAM_INT)
                : clean_param($value, PARAM_TEXT);
        }
    }

    /**
     * Array to obj function
     * @param array $array
     * @param bool|int $recursive
     * @param int $countrecursive
     * @return \stdClass
     */
    public static function array_to_object($array, $recursive = true, &$countrecursive = 0) {
        $obj = new \stdClass();

        foreach ($array as $k => $v) {
            if (strlen($k)) {
                if (is_array($v) && (($recursive === true) || ($countrecursive < $recursive))) {
                    $countrecursive++;
                    $obj->{$k} = self::array_to_object($v, $countrecursive);
                } else {
                    $obj->{$k} = $v;
                }
            }
        }

        return $obj;
    }

    /**
     * Get context
     *
     * @return context
     */
    protected function get_context_for_dynamic_submission(): context {
        $courseid = $this->optional_param('courseid', null, PARAM_INT);
        $context = \context_course::instance($courseid);
        return $context;
    }

    /**
     * Set data
     *
     * @return void
     */
    public function set_data_for_dynamic_submission(): void {
        $data = (object) [
            'courseid' => $this->optional_param('courseid', 0, PARAM_INT),
        ];
        $this->set_data($data);
    }

    /**
     * Has access ?
     *
     * @return void
     * @throws moodle_exception
     */
    protected function check_access_for_dynamic_submission(): void {
        $context = $this->get_context_for_dynamic_submission();
        rule::require_use_allowed($context);
        if (!has_capability('local/notificationsagent:importrule', $context)) {
            throw new moodle_exception('importrulemissingcapability', 'local_notificationsagent');
        }
        // A role outlives a lapsed enrolment, so its capability is not enough: an active enrolment or
        // moodle/course:view is required, as require_login() requires on the pages.
        if ((int) $context->instanceid !== (int) SITEID && !is_enrolled($context, null, '', true) && !is_viewing($context)) {
            throw new moodle_exception('importrulemissingcapability', 'local_notificationsagent');
        }
    }

    /**
     * Get page URL
     *
     * @return moodle_url
     */
    protected function get_page_url_for_dynamic_submission(): moodle_url {
        $courseid = $this->optional_param('courseid', null, PARAM_INT);
        return new moodle_url('/local/notificationsagent/index.php', ['courseid' => $courseid]);
    }

    /**
     * Form definition
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement('html', \html_writer::div(get_string('import_desc', 'local_notificationsagent'), 'py-3'));
        $mform->addElement('hidden', 'courseid');
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement(
            'filepicker',
            'importfile',
            get_string('import_choose', 'local_notificationsagent'),
            null,
            ['accepted_types' => '.json']
        );
        $mform->addRule('importfile', null, 'required');
    }
}
