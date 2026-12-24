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

namespace local_notificationsagent;

defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once("$CFG->dirroot/local/notificationsagent/lib.php");

use context;
use core\task\manager;
use moodle_url;
use context_course;
use local_notificationsagent\notificationsagent;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\helper\helper;
use local_notificationsagent\local\rule_eraser;
use notificationscondition_ac\ac;
use notificationscondition_ac\custominfo;
use stdClass;

/**
 * Class rule manages the rules for notifications in the notifications agent system.
 */
class rule {
    /** @var int $id Unique identifier for the rule */
    private $id;

    /** @var string $name Name of the rule */
    private $name;

    /** @var string $description Description of the rule */
    private $description;

    /** @var int $status Status of the rule, default is 0 */
    private $status = 0;

    /** @var int $createdby User ID of the creator */
    private $createdby;

    /** @var int $createdat Timestamp when the rule was created */
    private $createdat;

    /** @var int $shared Flag indicating if the rule is shared, default is 1 */
    private $shared = 1;

    /** @var int $defaultrule Flag indicating if it is a default rule, default is 1 */
    private $defaultrule = 1;

    /** @var int $template Flag indicating if the rule is a template, default is 1 */
    private $template = 1;

    /** @var int $forced Flag indicating if the rule is forced, default is 1 */
    private $forced = 1;

    /** @var int $assigned Flag indicating if the rule is assigned, default is 1 */
    private $assigned = 1;

    /** @var int $timesfired Number of times the rule has to be fired, default is 1 */
    private $timesfired = 1;

    /** @var int $runtime Execution runtime in seconds, default is 86400 */
    private $runtime = 86400;

    /** @var int $deleted Soft delete flag, default is 0 */
    private $deleted = 0;

    /** @var mixed $ac Access control instance or null */
    private $ac = null;

    /** @var array $conditions List of conditions for the rule */
    private $conditions = [];

    /** @var array $exceptions List of exceptions for the rule */
    private $exceptions = [];

    /** @var array $actions List of actions for the rule */
    private $actions;

    /** @var bool $isgeneric Flag indicating if the rule is generic */
    private $isgeneric;

    /** @var array<int, bool> Per-request cache of rule genericity. */
    private static $isgenericcache = [];

    /** @var mixed $dataform Data form associated with the rule */
    private $dataform;

    /** @var int $action Flag indicating the action add, edit, clone */
    private $ruleaction = self::RULE_ADD;

    /** @var bool Whether trigger rebuild was queued after the last save_form call */
    private $rebuildqueued = false;

    /** @var string Separator for placeholders */
    public const SEPARATOR = '______________________';

    /** @var string[] List of allowed placeholders in rule templates */
    private const PLACEHOLDERS
        = [
            'User_FirstName', 'User_LastName', 'User_Email', 'User_Username', 'User_Address',
        ];

    /** @var string[] List of allowed placeholders in rule templates */
    private const PLACEHOLDERS_GEN
        = [
            'Course_FullName', 'Course_Url', 'Course_Category_Name', 'Teacher_FirstName', 'Teacher_LastName',
            'Teacher_Email',
            'Teacher_Username',
            'Teacher_Address', 'Current_time',
            self::SEPARATOR, 'Follow_Link',
        ];

    /** @var int The reader of a public sink (a forum post, a report row): nobody's identity fields are shown there */
    public const PUBLIC_READER = 0;

    /** @var array Types of a rule */
    private const RULE_TYPES
        = [
            0 => 'template',
            1 => 'rule',
        ];
    /** @var int Template type identifier */
    public const TEMPLATE_TYPE = 0;
    /** @var int Rule type identifier */
    public const RULE_TYPE = 1;

    /** @var string Rule type identifier */
    public const RULE_ADD = 'add';
    /** @var string Rule type identifier */
    public const RULE_EDIT = 'edit';
    /** @var string Rule type identifier */
    public const RULE_CLONE = 'clone';
    /** @var string Rule type identifier */
    public const RULE_ONLY = 'only';

    /** Effect: read a rule in a course (export, report, context check, the source of a clone). */
    public const EFFECT_VIEW = 'view';
    /** Effect: change a rule (edit, pause or resume). */
    public const EFFECT_MANAGE = 'manage';
    /** Effect: change the courses and categories a rule is assigned to; {@see helper\rule_assignment} asks each of them. */
    public const EFFECT_ASSIGN = 'assign';
    /** Effect: delete a rule. */
    public const EFFECT_DELETE = 'delete';
    /** Effect: offer one's own rule to the site, or withdraw the offer. */
    public const EFFECT_SHARE = 'share';
    /** Effect: an administrator accepts or rejects a rule its owner offered to the site. */
    public const EFFECT_REVIEW_SHARE = 'reviewshare';

    /** @var int Status of a rule that is enabled */
    public const RESUME_RULE = 0;
    /** @var int The status of a rule that is disabled */
    public const PAUSE_RULE = 1;
    /** @var string Verdict on a restored rule whose elements a save would accept */
    public const RESTORE_ACCEPTED = 'accepted';
    /** @var string Verdict on a restored rule that names an item the course does not have: it stays paused */
    public const RESTORE_UNRESOLVED = 'unresolved';
    /** @var string Verdict on a restored rule with an element the restorer may not write: it is not restored */
    public const RESTORE_REFUSED = 'refused';
    /** @var int Status of a rule that is shared with the administrator */
    public const SHARED_RULE = 0;
    /** @var int The status of a rule that is not shared with the administrador */
    public const UNSHARED_RULE = 1;
    /** @var int Status of a rule that is forced */
    public const FORCED_RULE = 0;
    /** @var int The status of a rule that is not forced */
    public const NONFORCED_RULE = 1;
    /** @var int Minimum number of rule executions */
    public const MINIMUM_EXECUTION = 1;
    /** @var int Maximum number of rule executions */
    public const MAXIMUM_EXECUTION = 99999999999;
    /** @var int Minimum days of rule execution */
    public const MINIMUM_RUNTIME = 1;
    /** @var int Whose count remembers when the rule was last saved in a course: nobody's */
    public const SAVED_USERID = 0;

    /**
     * Constructs a Rule object and initializes its properties from a record in the database.
     *
     * If an ID is provided, the constructor will attempt to retrieve the corresponding
     * record from the `notificationsagent_rule` table and populate the object's properties.
     * It also loads additional related information such as access controls, conditions,
     * exceptions, and actions associated with the rule.
     *
     * @param int|null $id Optional ID of the rule to load from the database.
     * @param int $type
     * @param string $ruleaction
     *
     */
    public function __construct($id = null, $type = self::RULE_TYPE, $ruleaction = self::RULE_ADD) {
        global $DB;

        if (is_null($id)) {
            $this->set_template($type);
            return;
        }

        $this->ruleaction = $ruleaction;

        // Retrieve the rule record from the database based on the provided ID.
        $rule = $DB->get_record('notificationsagent_rule', ['id' => $id]);
        $this->set_id($rule->id);

        // Set all properties if ruleaction is not RULE_CLONE.
        if (in_array($this->ruleaction, [self::RULE_ADD, self::RULE_EDIT, self::RULE_ONLY, self::RULE_CLONE])) {
            // Set the properties of the rule object.
            $this->set_name($rule->name);
            $this->set_description($rule->description);
            $this->set_status($rule->status);
            $this->set_createdby($rule->createdby);
            $this->set_createdat($rule->createdat);
            $this->set_template($this->ruleaction == self::RULE_CLONE ? $type : $rule->template);
            if ($this->ruleaction != self::RULE_CLONE) {
                // Offered, approved and required are what somebody made of the source: the copy is its writer's.
                $this->set_shared($rule->shared);
                $this->set_defaultrule($rule->defaultrule);
                $this->set_forced($rule->forced);
            }
            $this->set_timesfired($rule->timesfired);
            $this->set_runtime($rule->runtime);
            $this->set_deleted((int) $rule->deleted);
        }

        // Set load additional rule details if ruleaction is not RULE_ONLY.
        if ($this->ruleaction != self::RULE_ONLY) {
            $this->load_ac(); // Load access control settings.
            $this->load_conditions(); // Load rule conditions.
            $this->load_exceptions(); // Load rule exceptions.
            $this->load_actions(); // Load rule actions.
            $this->is_generic(); // Check if the rule is generic.
            $this->load_dataform(); // Load the data form associated with the rule.
        }
    }

    /**
     * A function to convert the object properties into a record.
     *
     * @return object
     */
    public function to_record() {
        $record = [
            'id' => $this->get_id(),
            'name' => $this->get_name(),
            'description' => $this->get_description(),
            'status' => $this->get_status(),
            'createdby' => $this->get_createdby(),
            'createdat' => $this->get_createdat(),
            'shared' => $this->get_shared(),
            'defaultrule' => $this->get_defaultrule(),
            'template' => $this->get_template(),
            'forced' => $this->get_forced(),
            'timesfired' => $this->get_timesfired(),
            'runtime' => $this->get_runtime(),
        ];

        return (object) $record;
    }

    /**
     * Creates a new rule instance.
     *
     * If an ID is provided, it will initialize the rule object with data from the database.
     * If no ID is provided, it will create a new, empty rule object.
     *
     * @param int|null $id Optional ID of the rule to load from the database.
     *
     * @return rule The newly created rule object.
     */
    public static function create_instance($id = null) {
        global $DB;
        if (empty($id)) {
            return null;
        }
        if ($DB->record_exists('notificationsagent_rule', ['id' => $id])) {
            return new rule($id);
        }

        return null;
    }

    /**
     * Get the rules from index view
     *
     * @param context $context context object
     * @param int $courseid course id
     * @param int $orderid if of order
     *
     * @return array $instances Rule object
     */
    public static function get_rules_index($context, $courseid, $orderid = null) {
        $rules = [];
        $instances = [];

        if ($courseid == SITEID && has_capability('local/notificationsagent:managesiterule', $context)) {
            $rules = [...$rules, ...self::get_shared_rules()];
        }

        if (has_capability('local/notificationsagent:manageownrule', $context)) {
            $rules = [...$rules, ...self::get_owner_rules_by_course($courseid)];
        }
        if (
            has_capability('local/notificationsagent:viewcourserule', $context)
            || has_capability('local/notificationsagent:managecourserule', $context)
        ) {
            $rules = [...$rules, ...self::get_course_rules_forced($courseid)];
            $rules = [...$rules, ...self::get_course_rules($courseid, true, null, false, true)];
        }
        if (has_capability('moodle/category:viewhiddencategories', $context)) {
            if (
                has_capability('local/notificationsagent:viewcourserule', $context)
                || has_capability(
                    'local/notificationsagent:managecourserule',
                    $context
                )
            ) {
                $rules = [...$rules, ...self::get_course_rules($courseid, true, null, false, true)];
            }
            if (has_capability('local/notificationsagent:manageallrule', $context)) {
                $rules = [...$rules, ...self::get_course_rules($courseid, false, null, false, true)];
            }
        }
        $rules = array_unique($rules, SORT_REGULAR);

        if (!empty($rules)) {
            foreach ($rules as $rule) {
                $instances[] = self::create_instance($rule->id);
            }
        }
        $order = 0;
        if ($orderid) {
            switch ($orderid) {
                case 1:
                    $orderstring = 'status';
                    break;
                case 2:
                    $orderstring = 'status';
                    $order = 1;
                    break;
                case 3:
                    $orderstring = 'forced';
                    break;
                case 4:
                    $orderstring = 'shared';
                    break;
                case 5:
                    $orderstring = 'broken';
                    break;
                case 6:
                    $orderstring = 'template';
                    $order = 1;
                    break;
                case 7:
                    $orderstring = 'template';
                    break;
            }
            $instances = self::order_rules_by_field($instances, $orderstring, $order, $courseid);
        }
        return $instances;
    }

    /**
     * Get the rules from assign view
     *
     * @param context $context context object
     * @param integer $courseid course id
     *
     * @return array $instances Rule object
     */
    public static function get_rules_assign($context, $courseid) {
        $rules = [];
        $instances = [];

        if ($courseid != SITEID && has_capability('local/notificationsagent:managecourserule', $context)) {
            $rules = array_unique(
                [
                    ...self::get_owner_rules(),
                    ...self::get_course_rules($courseid, true, null, true, false),
                    ...self::get_assigned_templates($courseid),
                ],
                SORT_REGULAR
            );
        }

        if (!empty($rules)) {
            foreach ($rules as $rule) {
                $instances[] = self::create_instance($rule->id);
            }
        }

        return $instances;
    }

    /**
     * Retrieves the ID of the current rule.
     *
     * @return mixed The ID of the rule.
     */
    public function get_id() {
        return $this->id;
    }

    /**
     * Check if the object is new by checking if the id is null.
     *
     * @return bool
     */
    private function is_new() {
        return is_null($this->id) || $this->ruleaction == self::RULE_CLONE;
    }

    /**
     * Retrieves the name of the rule.
     *
     * @return mixed The name of the rule.
     */
    public function get_name() {
        return $this->name;
    }

    /**
     * Sets the name of the rule.
     *
     * @param mixed $name The new name for the rule.
     */
    public function set_name($name): void {
        $this->name = $name;
    }

    /**
     * Retrieves the description of the rule.
     *
     * @return mixed The description of the rule.
     */
    public function get_description() {
        return $this->description;
    }

    /**
     * load array data for form
     */
    public function load_dataform(): void {
        $ruleaction = $this->ruleaction == self::RULE_CLONE ? editrule_form::FORM_JSON_ACTION_INSERT
            : editrule_form::FORM_JSON_ACTION_UPDATE;

        $data = [];
        $data["title"] = $this->get_name();
        $data["timesfired"] = $this->get_timesfired();
        $runtime = $this->get_runtime_format();
        $data["runtime_group[runtime_days]"] = $runtime["days"];
        $data["runtime_group[runtime_hours]"] = $runtime["hours"];
        $data["runtime_group[runtime_minutes]"] = $runtime["minutes"];
        $this->dataform = $data;

        if ($this->get_ac()) {
            $dataformac = $this->get_ac()->load_dataform();
            $this->dataform = array_merge($this->dataform, $dataformac);
        }

        $jsoncondition = [];
        foreach ($this->get_conditions() as $condition) {
            $dataformconditions = $condition->load_dataform();
            $this->dataform = array_merge($this->dataform, $dataformconditions);
            $jsoncondition[$condition->get_id()] = ["pluginname" => $condition->get_subtype(), "action" => $ruleaction];
        }
        $this->dataform = array_merge($this->dataform, [editrule_form::FORM_JSON_CONDITION => json_encode($jsoncondition)]);

        $jsonexception = [];
        foreach ($this->get_exceptions() as $exception) {
            $dataformexceptions = $exception->load_dataform();
            $this->dataform = array_merge($this->dataform, $dataformexceptions);
            $jsonexception[$exception->get_id()] = ["pluginname" => $exception->get_subtype(), "action" => $ruleaction];
        }
        $this->dataform = array_merge($this->dataform, [editrule_form::FORM_JSON_EXCEPTION => json_encode($jsonexception)]);

        $jsonactions = [];
        foreach ($this->get_actions() as $action) {
            $dataformactions = $action->load_dataform();
            $this->dataform = array_merge($this->dataform, $dataformactions);
            $jsonactions[$action->get_id()] = ["pluginname" => $action->get_subtype(), "action" => $ruleaction];
        }
        $this->dataform = array_merge($this->dataform, [editrule_form::FORM_JSON_ACTION => json_encode($jsonactions)]);
    }

    /**
     * load array data for export
     */
    public function load_dataexport(): array {
        $data = [];
        $data["title"] = $this->get_name();
        $data["description"] = $this->get_description();
        $data["type"] = $this->get_template();
        $data["timesfired"] = $this->get_timesfired();
        $runtime = $this->get_runtime_format();
        $data["runtime_group"]["runtime_days"] = $runtime["days"];
        $data["runtime_group"]["runtime_hours"] = $runtime["hours"];
        $data["runtime_group"]["runtime_minutes"] = $runtime["minutes"];

        if ($this->get_ac()) {
            $data = [...$data, ...$this->get_ac()->load_dataform()];
        }

        $jsoncondition = [];
        foreach ($this->get_conditions() as $condition) {
            $data = [...$data, ...$condition->load_dataform()];
            $jsoncondition[$condition->get_id()] = [
                "pluginname" => $condition->get_subtype(),
                "action" => editrule_form::FORM_JSON_ACTION_INSERT,
            ];
        }
        $data[editrule_form::FORM_JSON_CONDITION] = json_encode($jsoncondition);

        $jsonexception = [];
        foreach ($this->get_exceptions() as $exception) {
            $data = array_merge($data, $exception->load_dataform());
            $jsonexception[$exception->get_id()] = [
                "pluginname" => $exception->get_subtype(),
                "action" => editrule_form::FORM_JSON_ACTION_INSERT,
            ];
        }
        $data[editrule_form::FORM_JSON_EXCEPTION] = json_encode($jsonexception);

        $jsonactions = [];
        foreach ($this->get_actions() as $action) {
            $data = array_merge($data, $action->load_dataform());
            $jsonactions[$action->get_id()] = [
                "pluginname" => $action->get_subtype(),
                "action" => editrule_form::FORM_JSON_ACTION_INSERT,
            ];
        }
        $data[editrule_form::FORM_JSON_ACTION] = json_encode($jsonactions);

        return $data;
    }

    /**
     * Get validation from each subplugin
     *
     * @param int $courseid
     */
    public function validation($courseid): bool {
        foreach ($this->get_conditions_to_evaluate() as $condition) {
            if (!$condition->validation($courseid)) {
                return false;
            }
        }

        foreach ($this->get_exceptions() as $exception) {
            if (!$exception->validation($courseid)) {
                return false;
            }
        }

        foreach ($this->get_actions() as $action) {
            if (!$action->validation($courseid)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Retrieves the data form array.
     *
     * This method returns the array representing the data form which
     * may contain various settings and values associated with the rule.
     *
     * @return array The data form array.
     */
    public function get_dataform() {
        return $this->dataform;
    }

    /**
     * Set the description of the object.
     *
     * @param string $description The new description
     *
     * @return void
     */
    public function set_description($description): void {
        $this->description = $description;
    }

    /**
     * Get the 'activity completions'.
     *
     * @return notificationconditionplugin|null The 'ac' subplugin instance if loaded, null otherwise.
     */
    public function get_ac() {
        return $this->ac;
    }

    /**
     * Load the 'ac' type condition from the database and initialize the 'ac' property.
     *
     * @return void
     */
    private function load_ac() {
        global $DB;

        if (
            $ac = $DB->get_record(
                'notificationsagent_condition',
                ['ruleid' => $this->id, 'type' => notificationplugin::TYPE_CONDITION, 'pluginname' => 'ac']
            )
        ) {
            $this->ac = notificationplugin::create_instance($ac->id, $ac->type, $ac->pluginname, $this->to_record());
        }
    }

    /**
     * Get conditions based on the plugin name.
     *
     * @param mixed $pluginname (optional) The plugin name to filter conditions.
     *
     * @return array The filtered conditions.
     */
    public function get_conditions($pluginname = null) {
        $conditions = [];
        if ($pluginname) {
            foreach ($this->conditions as $condition) {
                if ($condition->get_pluginname() == $pluginname) {
                    $conditions[$condition->get_id()] = $condition;
                }
            }
        } else {
            $conditions = $this->conditions;
        }
        return $conditions;
    }

    /**
     * Get a condition by plugin name.
     *
     * @param string $pluginname The name of the plugin
     *
     * @return mixed The condition object or null if not found
     */
    public function get_condition($pluginname) {
        foreach ($this->conditions as $condition) {
            if ($condition->get_pluginname() == $pluginname) {
                return $condition;
            }
        }
        return null;
    }

    /**
     * Get the conditions to evaluate.
     *
     * @return array
     */
    public function get_conditions_to_evaluate() {
        $conditions = $this->get_conditions() ?: [];

        if ($this->get_ac()) {
            $conditions[] = $this->get_ac();
        }

        return $conditions;
    }

    /**
     * Load conditions from the database and assign them to the current instance.
     */
    private function load_conditions() {
        global $DB;

        $selectconditions = $DB->get_records_select(
            'notificationsagent_condition',
            'ruleid = ? AND type = ? AND complementary = ? AND pluginname <> ?',
            [$this->id, notificationplugin::TYPE_CONDITION, notificationplugin::COMPLEMENTARY_CONDITION, ac::NAME]
        );
        $this->conditions = notificationplugin::create_subplugins($selectconditions, $this->to_record());
    }

    /**
     * Retrieve the exceptions associated with the current object.
     *
     * @return array The exceptions associated with the current object.
     */
    public function get_exceptions() {
        return $this->exceptions;
    }

    /**
     * Loads exceptions from the database and initializes the exceptions property.
     */
    private function load_exceptions() {
        global $DB;

        $selectexceptions = $DB->get_records_select(
            'notificationsagent_condition',
            'ruleid = ? AND type = ? AND complementary = ? AND pluginname <> ?',
            [$this->id, notificationplugin::TYPE_CONDITION, notificationplugin::COMPLEMENTARY_EXCEPTION, ac::NAME]
        );
        $this->exceptions = notificationplugin::create_subplugins($selectexceptions, $this->to_record());
    }

    /**
     * Get the actions.
     *
     * @return mixed
     */
    public function get_actions() {
        return $this->actions;
    }

    /**
     * Load actions from the database and create subplugins.
     */
    private function load_actions() {
        global $DB;

        $selectactions = $DB->get_records(
            'notificationsagent_action',
            ['ruleid' => $this->id, 'type' => notificationplugin::TYPE_ACTION]
        );

        $this->actions = notificationplugin::create_subplugins($selectactions, $this->to_record());
    }

    /**
     * Whether an element of this rule (condition, exception, availability or action) belongs to a subplugin that
     * cannot run: disabled by the administrator, or installed with its code gone.
     *
     * Such a rule does not run at all ({@see engine\notificationsagent_engine}), and runs again unchanged once the
     * subplugin is back. Skipping the element alone would widen the rule: without a condition or an exception it
     * fires for users it excluded. Read from the stored rows, not the loaded elements:
     * {@see notificationplugin::create_subplugins()} leaves out an element whose code is gone.
     *
     * @return bool
     */
    public function uses_disabled_subplugin(): bool {
        global $DB;

        $tables = [
            notificationplugin::TYPE_CONDITION => 'notificationsagent_condition',
            notificationplugin::TYPE_ACTION => 'notificationsagent_action',
        ];
        foreach ($tables as $type => $table) {
            $enabled = \core_plugin_manager::instance()->get_enabled_plugins('notifications' . $type) ?? [];
            $present = \core_component::get_plugin_list('notifications' . $type);
            $names = $DB->get_fieldset_sql('SELECT DISTINCT pluginname FROM {' . $table . '} WHERE ruleid = ?', [$this->get_id()]);
            foreach ($names as $name) {
                if (!isset($enabled[$name]) || !isset($present[$name])) {
                    return true;
                }
            }
        }

        return $this->uses_disabled_availability_type();
    }

    /**
     * Whether the stored availability tree of the rule names a type of an availability plugin that is not enabled.
     *
     * Core decodes the tree leniently and drops a node whose plugin is disabled or gone, which turns an AND tree
     * into a wider one: the rule would fire for users the node excluded.
     *
     * @return bool
     */
    private function uses_disabled_availability_type(): bool {
        global $DB;

        $enabled = \core_plugin_manager::instance()->get_enabled_plugins('availability') ?? [];
        $rows = $DB->get_fieldset_select(
            'notificationsagent_condition',
            'parameters',
            'ruleid = ? AND type = ? AND pluginname = ?',
            [$this->get_id(), notificationplugin::TYPE_CONDITION, ac::NAME]
        );
        foreach ($rows as $parameters) {
            $tree = json_decode((string) $parameters);
            $pending = is_object($tree) ? [$tree] : [];
            while ($pending) {
                $node = array_pop($pending);
                if (isset($node->type) && (!is_string($node->type) || !isset($enabled[$node->type]))) {
                    return true;
                }
                foreach ((is_array($node->c ?? null) ? $node->c : []) as $child) {
                    if (is_object($child)) {
                        $pending[] = $child;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Check if the object is generic.
     */
    private function is_generic() {
        $isgeneric = false;
        if ($this->is_subplugin_generic($this->get_conditions()) && $this->is_subplugin_generic($this->get_exceptions())) {
            $isgeneric = true;
        }

        $this->set_isgeneric($isgeneric);
    }

    /**
     * Check if the rule has any generic conditions or exceptions
     *
     * @param array $subplugins Conditions plugin
     *
     * @return bool $isgeneric Is there any condition or exception as a generic?
     */
    private function is_subplugin_generic($subplugins) {
        foreach ($subplugins as $subplugin) {
            if (!$subplugin->is_generic()) {
                return false;
            }
        }
        return true;
    }

    /**
     * Delete actions from the notificationsagent_action table based on the ruleid.
     *
     * @return array The deleted actions
     */
    public function delete_actions() {
        global $DB;
        $this->actions = $DB->delete_records('notificationsagent_action', ['ruleid' => $this->get_id()]);
        return $this->actions;
    }

    /**
     * Delete all triggers records of the rule
     *
     * @param int $courseid
     *
     * @return void
     */
    private function delete_triggers($courseid = null) {
        global $DB;

        $where['ruleid'] = $this->get_id();
        if ($courseid) {
            $where['courseid'] = $courseid;
        }
        $DB->delete_records('notificationsagent_triggers', $where);
    }

    /**
     * Make what waits for the rule due now, wherever it does, so the next cron asks it with the rule as it is saved.
     *
     * For a save that changes what the rule asks: any other leaves the dates as good as they were, and thousands of triggers
     * due at one moment hold the queue for hours.
     *
     * A save schedules nobody new outside its own course. A row with its ruleoff marks an interval, and is left.
     *
     * @return void
     */
    private function wake_triggers(): void {
        global $DB;

        $now = notificationsagent::now();
        $DB->set_field_select(
            'notificationsagent_triggers',
            'startdate',
            $now,
            'ruleid = :ruleid AND ruleoff IS NULL AND startdate > :now',
            ['ruleid' => $this->get_id(), 'now' => $now]
        );
    }

    /**
     * Whether the rule's messages are for a course: it is a rule, not a template nor one an older version marked as deleted,
     * and is assigned to the course, to its category or to one above.
     *
     * The one answer for whoever schedules or sends. The assignment and the course's category change after a trigger is
     * written, so the engine asks again when it is due. A paused rule or a hidden course only waits, and is not asked here.
     *
     * @param int $courseid Course identifier
     * @return bool
     */
    public function runs_in_course(int $courseid): bool {
        if ((int) $this->get_template() !== self::RULE_TYPE || $this->get_deleted()) {
            return false;
        }
        $assigned = $this->get_assignedcontext();

        return in_array($courseid, array_map('intval', $assigned['course']), true)
            || array_intersect(
                array_map('intval', $assigned['category']),
                notificationsagent::get_category_ids_of_course($courseid)
            );
    }

    /**
     * Drop what is scheduled and cached for the rule in a course. The counts stay.
     *
     * @param int $courseid Course identifier
     * @return void
     */
    public function forget_course(int $courseid): void {
        $this->delete_triggers($courseid);
        $this->delete_cache_for_course($courseid);
    }

    /**
     * Delete cache rows for this rule in a single course.
     *
     * @param int $courseid Course identifier
     * @param bool $keepevents Keep what only an event could tell the conditions
     * @param string $andwhere Condition on the rows, with no parameters
     * @return void
     */
    private function delete_cache_for_course(int $courseid, bool $keepevents = false, string $andwhere = ''): void {
        global $DB;

        $params = ['courseid' => $courseid, 'ruleid' => $this->get_id()];
        if ($keepevents) {
            $kept = array_filter(
                [...$this->get_conditions(), ...$this->get_exceptions()],
                fn($element) => $element->tells() === notificationconditionplugin::TELLS_CONTENT
            );
            [$keptsql, $keptparams] = $DB->get_in_or_equal(
                array_map(fn($element) => $element->get_id(), $kept),
                SQL_PARAMS_NAMED,
                'kept',
                false,
                0
            );
            $andwhere .= ' AND conditionid ' . $keptsql;
            $params += $keptparams;
        }
        $DB->delete_records_select(
            'notificationsagent_cache',
            'courseid = :courseid
             AND conditionid IN (SELECT id FROM {notificationsagent_condition} WHERE ruleid = :ruleid)' . $andwhere,
            $params
        );
    }

    /**
     * Whether the last save_form call queued a background trigger rebuild.
     *
     * @return bool
     */
    public function was_rebuild_queued(): bool {
        return $this->rebuildqueued;
    }

    /**
     * Queue an adhoc task to rebuild triggers for a non-generic rule in a course.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @param int $token Rebuild token
     */
    public static function queue_rebuild_triggers_task(int $ruleid, int $courseid, int $token): void {
        $task = new \local_notificationsagent\task\rebuild_rule_triggers_task();
        $task->set_custom_data((object) [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
            'token' => $token,
        ]);
        manager::queue_adhoc_task($task, true);
    }

    /**
     * Rebuild cache and triggers for all conditions of this rule in a course.
     *
     * @param int $courseid Course identifier
     * @param int $token Expected rebuild token
     * @param bool $keep Not a save of the rule, but a course, a resume or an assignment that brought it here: what is
     *                   already scheduled stays
     * @param int[] $waiting Whom to leave alone: students, or everybody at once
     */
    public function rebuild_triggers_for_course(int $courseid, int $token, bool $keep = false, array $waiting = []): void {
        if ($courseid == SITEID || !notificationsagent::is_course_visible_for_rules($courseid)) {
            return;
        }

        if (notificationsagent::is_rebuild_superseded((int) $this->get_id(), $courseid, $token)) {
            return;
        }

        if (!$keep) {
            $this->delete_triggers($courseid);
            $this->delete_cache_for_course($courseid, true);
        }

        $subplugintuples = [];
        if ($this->get_ac()) {
            $subplugintuples[] = [$this->get_ac(), notificationplugin::COMPLEMENTARY_CONDITION];
        }
        foreach ($this->get_conditions() as $condition) {
            $subplugintuples[] = [$condition, notificationplugin::COMPLEMENTARY_CONDITION];
        }
        foreach ($this->get_exceptions() as $exception) {
            $subplugintuples[] = [$exception, notificationplugin::COMPLEMENTARY_EXCEPTION];
        }

        // One context for all, which keeps the rule {@see notificationsagent::generate_cache_triggers()} loads for the first.
        $context = new evaluationcontext();
        $context->set_courseid($courseid);
        $context->set_userid(0);
        foreach ($subplugintuples as [$subplugin, $complementary]) {
            if (notificationsagent::is_rebuild_superseded((int) $this->get_id(), $courseid, $token)) {
                return;
            }

            $context->set_params($subplugin->get_parameters());
            $context->set_timeaccess(notificationsagent::now());
            $context->set_complementary($complementary);

            notificationsagent::generate_cache_triggers($subplugin, $context, true, $waiting);
        }
    }

    /**
     * Set the conditions for the rule.
     *
     * This method assigns the provided conditions to the rule object. Conditions are
     * typically an array or a collection of criteria that must be met for the rule
     * to be applicable.
     *
     * @param mixed $conditions The conditions to set for the rule.
     *
     * @return void
     */
    public function set_conditions($conditions): void {
        $this->conditions = $conditions;
    }

    /**
     * Set the exceptions.
     *
     * @param mixed $exceptions
     */
    public function set_exceptions($exceptions): void {
        $this->exceptions = $exceptions;
    }

    /**
     * Set the actions.
     *
     * @param mixed $actions
     */
    public function set_actions($actions): void {
        $this->actions = $actions;
    }

    /**
     * Get the assigned property.
     *
     * @return mixed The assigned value
     */
    public function get_assigned() {
        return $this->assigned;
    }

    /**
     * Set the assigned property.
     *
     * @param mixed $assigned The new value for assigned
     *
     * @return void
     */
    public function set_assigned($assigned): void {
        $this->assigned = $assigned;
    }

    /**
     * Get the template.
     *
     * @return mixed
     */
    public function get_template() {
        return $this->template;
    }

    /**
     * Set the template.
     *
     * @param mixed $template
     */
    public function set_template($template): void {
        $this->template = $template;
    }

    /**
     * Get the status.
     *
     * @return mixed
     */
    public function get_status() {
        return $this->status;
    }

    /**
     * Set the status.
     *
     * @param mixed $status
     */
    public function set_status($status): void {
        $this->status = $status;
    }

    /**
     * Set the id.
     *
     * @param mixed $id
     */
    public function set_id($id): void {
        $this->id = $id;
    }

    /**
     * Get the createdby.
     *
     * @return mixed
     */
    public function get_createdby() {
        return $this->createdby;
    }

    /**
     * Set the createdby.
     *
     * @param mixed $createdby
     */
    public function set_createdby($createdby): void {
        $this->createdby = $createdby;
    }

    /**
     * Get the createdat.
     *
     * @return mixed
     */
    public function get_createdat() {
        return $this->createdat;
    }

    /**
     * Set the createdat.
     *
     * @param mixed $createdat
     */
    public function set_createdat($createdat): void {
        $this->createdat = $createdat;
    }

    /**
     * Get the value of forced.
     *
     * @return mixed
     */
    public function get_forced() {
        return $this->forced;
    }

    /**
     * Set the value of forced.
     *
     * @param mixed $forced
     */
    public function set_forced($forced): void {
        $this->forced = $forced;
    }

    /**
     * Get the value of shared.
     *
     * @return mixed
     */
    public function get_shared() {
        return $this->shared;
    }

    /**
     * Set the value of shared.
     *
     * @param mixed $shared The new value for shared.
     */
    public function set_shared($shared): void {
        $this->shared = $shared;
    }

    /**
     * Get the default rule.
     *
     * @return mixed
     */
    public function get_defaultrule() {
        return $this->defaultrule;
    }

    /**
     * Set the default rule.
     *
     * @param mixed $defaultrule
     */
    public function set_defaultrule($defaultrule): void {
        $this->defaultrule = $defaultrule;
    }

    /**
     * Get the number of times the rule has been fired.
     *
     * @return int The times fired.
     */
    public function get_timesfired() {
        return $this->timesfired;
    }

    /**
     * Set the number of times the rule has been fired.
     *
     * @param int $timesfired The new number of times fired.
     */
    public function set_timesfired($timesfired): void {
        $this->timesfired = $timesfired;
    }

    /**
     * Get the runtime configuration.
     *
     * @return mixed The runtime configuration.
     */
    public function get_runtime() {
        return $this->runtime;
    }

    /**
     * Set the runtime configuration.
     *
     * @param mixed $runtime The new runtime configuration.
     */
    public function set_runtime($runtime): void {
        $this->runtime = $runtime;
    }

    /**
     * Check if the rule is generic.
     *
     * @return bool true if the rule is generic, false otherwise.
     */
    public function get_isgeneric() {
        return $this->isgeneric;
    }

    /**
     * Set the rule as generic or not.
     *
     * @param bool $isgeneric true to set the rule as generic, false otherwise.
     */
    public function set_isgeneric($isgeneric): void {
        $this->isgeneric = $isgeneric;
    }

    /**
     * Clear cached is-generic state for one rule or for all rules.
     *
     * @param int|null $ruleid Rule identifier, or null to clear the entire cache
     */
    public static function reset_isgeneric_cache(?int $ruleid = null): void {
        if ($ruleid === null) {
            self::$isgenericcache = [];
            return;
        }

        unset(self::$isgenericcache[$ruleid]);
    }

    /**
     * Check whether a rule is fully generic (all conditions and exceptions are generic).
     *
     * @param int $ruleid Rule identifier
     * @return bool
     */
    public static function is_rule_generic($ruleid): bool {
        if (!isset(self::$isgenericcache[$ruleid])) {
            $rule = self::create_instance($ruleid);
            self::$isgenericcache[$ruleid] = $rule ? (bool) $rule->get_isgeneric() : true;
        }
        return self::$isgenericcache[$ruleid];
    }

    /**
     * Evaluates the rule based on the provided context by checking conditions and exceptions.
     *
     * This method iterates over all conditions of the rule and evaluates them.
     * If any condition evaluates to false, it sets a time trigger for re-evaluation and returns false.
     * If all conditions pass, it then checks for exceptions in a similar manner.
     * If no exceptions are triggered, it sets a time trigger for the rule to be executed and returns true.
     *
     * @param evaluationcontext $context The context in which the rule is being evaluated.
     *
     * @return bool True if all conditions are met and no exceptions are triggered, false otherwise.
     */
    public function evaluate(evaluationcontext $context): bool {
        // Evaluate conditions.
        $conditions = $this->get_conditions_to_evaluate();

        foreach ($conditions as $condition) {
            $context->set_params($condition->get_parameters());
            $context->set_complementary(false);
            // Nobody is the generic user: the restriction beside date conditions is asked of each student.
            $result = $condition === $this->get_ac() && (int) $context->get_userid() === notificationsagent::GENERIC_USERID
                ? $this->get_audience($context) !== []
                : $condition->evaluate($context);
            if ($result === false) {
                $this->reschedule($condition, $context);

                return false;
            }
        }
        // Evaluate exceptions.
        foreach ($this->exceptions as $exception) {
            $context->set_params($exception->get_parameters());
            $context->set_complementary(true);
            $result = $exception->evaluate($context);
            if ($result === true) {
                $this->reschedule($exception, $context);

                return false;
            }
        }

        // Set a time trigger for the rule to be executed.
        $this->replace_trigger($context, [
            'startdate' => notificationsagent::now() + $this->get_runtime(),
            'ruleoff' => notificationsagent::now(),
            'conditionid' => $context->get_triggercondition(),
        ]);

        // All conditions are met, and no exceptions are triggered.
        return true;
    }

    /**
     * Replace every trigger of the evaluated user by the next one of the element that kept the rule from firing.
     *
     * The trigger that brought the rule here may be another condition's, or the row that marks the interval between
     * two firings: left behind, either would hold the rule for this user for good. An element that names no next
     * date is waited for by its observer. The restriction, and an exception only a task sees end, have none, so they are
     * asked again a day later, for as long as it is news ({@see engine\gate}). A student who came after a rule of dates went
     * out is not asked again: once they meet the restriction, the next firing reaches them with everybody. For a week after a
     * save in the course that no firing followed, they are: it asked for them, and there may be none.
     *
     * @param notificationconditionplugin $element The condition that is false or the exception that is true
     * @param evaluationcontext $context The context, with the element's parameters set
     * @return void
     */
    private function reschedule(notificationconditionplugin $element, evaluationcontext $context): void {
        $next = null;
        if ($element !== $this->get_ac()) {
            $next = $element->estimate_next_time($context);
            $askagain = $context->is_complementary() && $element->is_seen_by_task_only();
        } else {
            $courseid = (int) $context->get_courseid();
            $since = max(
                $this->get_history($courseid, notificationsagent::GENERIC_USERID)[1],
                notificationsagent::now() - WEEKSECS
            );
            $askagain = !$this->is_broadcast() || (int) $context->get_userid() === notificationsagent::GENERIC_USERID
                || $this->get_time_saved($courseid) > $since;
        }
        if (empty($next) && $askagain) {
            $next = notificationsagent::now() + DAYSECS;
        }

        $this->replace_trigger($context, empty($next) ? null : [
            'startdate' => max((int) $next, notificationsagent::now()),
            'conditionid' => $element->get_id(),
        ]);
    }

    /**
     * Leave the evaluated user of the rule with this trigger only, or with none.
     *
     * @param evaluationcontext $context The context
     * @param array|null $trigger The trigger: startdate, conditionid and, for the interval between firings, ruleoff
     * @return void
     */
    private function replace_trigger(evaluationcontext $context, ?array $trigger): void {
        $owner = [
            'userid' => $context->get_userid(),
            'courseid' => $context->get_courseid(),
            'ruleid' => $this->get_id(),
        ];
        notificationsagent::set_time_trigger(
            ['(userid = ? AND courseid = ? AND ruleid = ?)'],
            $trigger === null ? [] : [$owner + $trigger],
            array_values($owner)
        );
    }

    /**
     * Whether the rule has gone out, since a moment, to every student a course has now.
     *
     * @param int $courseid Course id
     * @param int $since The moment
     * @return bool False when it went out to nobody
     */
    public function has_told_everybody(int $courseid, int $since): bool {
        $told = $this->get_told($courseid, $since);

        return $told && !array_diff_key(notificationsagent::get_usersbycourse(context_course::instance($courseid)), $told);
    }

    /**
     * Whom the rule has gone out to since a moment, whether alone or with the course.
     *
     * @param int $courseid Course id
     * @param int $since The moment
     * @return array Keyed by user id
     */
    private function get_told(int $courseid, int $since): array {
        global $DB;

        return $DB->get_records_select_menu(
            'notificationsagent_launched',
            'ruleid = :ruleid AND courseid = :courseid AND userid > 0 AND timesfired > 0 AND timemodified >= :since',
            ['ruleid' => $this->get_id(), 'courseid' => $courseid, 'since' => $since],
            '',
            'userid, timemodified'
        );
    }

    /**
     * The students of the course a date rule is for: all of them, or those its availability restriction lets through.
     *
     * Of a rule about new content, those who were not told of it yet: who joined late, or was told before an edit, was.
     *
     * @param evaluationcontext $context The context
     * @return array Users keyed by id
     */
    public function get_audience(evaluationcontext $context): array {
        if ($context->get_audience() === null) {
            $students = notificationsagent::get_usersbycourse(context_course::instance($context->get_courseid()));
            if ($ac = $this->get_ac()) {
                $asked = clone $context;
                $asked->set_params($ac->get_parameters());
                $asked->set_complementary(false);
                $students = array_filter($students, function ($student) use ($ac, $asked) {
                    $asked->set_userid($student->id);
                    return $ac->evaluate($asked);
                });
            }
            foreach ($this->get_conditions() as $condition) {
                if ($condition->tells() === notificationconditionplugin::TELLS_CONTENT) {
                    $asked = clone $context;
                    $asked->set_params($condition->get_parameters());
                    $added = $condition->get_moment($asked);
                    $told = $added ? $this->get_told((int) $context->get_courseid(), $added) : [];
                    $students = array_diff_key($students, $told);
                }
            }
            $context->set_audience($students);
        }

        return $context->get_audience();
    }

    /**
     * Whether something each student does, or does not do, is news to the rule.
     *
     * Such a rule is woken by the student it happens to. An exception or a restriction about each student only holds a rule
     * back, and a number of times only counts: beside dates alone, the rule is woken by the dates.
     *
     * @return bool
     */
    public function is_about_each_student(): bool {
        foreach ($this->get_conditions() as $condition) {
            if (in_array($condition->tells(), [notificationconditionplugin::TELLS_ACT, notificationconditionplugin::TELLS_FACT])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the rule fires once for the whole course, not once for each student.
     *
     * A rule of nothing but an availability restriction has only generic conditions (none), and still belongs to each
     * student: nothing but the restriction says when it is due.
     *
     * @return bool
     */
    public function is_broadcast(): bool {
        return $this->get_isgeneric() && ($this->get_conditions() || $this->get_exceptions());
    }

    /**
     * Whether the rule's availability restriction only chooses whom a rule of dates is for ({@see self::is_broadcast()}).
     *
     * Such a restriction schedules nothing: the dates do, for the whole course. With exceptions alone beside it, nothing else
     * says when to look.
     *
     * @param int $ruleid Rule id
     * @return bool
     */
    public static function restricts_audience($ruleid): bool {
        $rule = self::is_rule_generic($ruleid) ? self::create_instance($ruleid) : null;

        return $rule && $rule->get_ac() && $rule->is_broadcast() && $rule->get_conditions();
    }

    /**
     * Whether an action is for one student: sent to each, or addressed to this one.
     *
     * A forum post, or a message to somebody else, is one for the whole course whoever the rule is evaluated for.
     *
     * @param notificationactionplugin $action The action
     * @param int $userid The student
     * @return bool
     */
    public static function is_action_for(notificationactionplugin $action, int $userid): bool {
        $parameters = json_decode((string) $action->get_parameters(), true);

        return !$action->is_send_once(notificationsagent::GENERIC_USERID)
            || (int) ($parameters[notificationplugin::UI_USER] ?? 0) === $userid;
    }

    /**
     * Whether a condition or an exception names an activity that is not one of the course's.
     *
     * @param int $courseid Course id
     * @return bool
     */
    public function names_activity_of_another_course(int $courseid): bool {
        foreach ([...array_values($this->get_conditions()), ...array_values($this->get_exceptions())] as $element) {
            if ($element->names_activity_of_another_course($courseid)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether any action of the rule is for this student ({@see self::is_action_for()}).
     *
     * @param int $userid The student
     * @return bool
     */
    public function has_action_for(int $userid): bool {
        foreach ($this->get_actions() as $action) {
            if (self::is_action_for($action, $userid)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return list of placeholders.
     *
     * @param bool $generic
     *
     * @return array
     */
    public static function get_placeholders($generic): array {
        if ($generic) {
            return array_merge(self::PLACEHOLDERS, self::PLACEHOLDERS_GEN);
        }

        return self::PLACEHOLDERS_GEN;
    }

    /**
     * Replace placeholders with actual values in the given parameters.
     *
     * The e-mail address, user name and address of the user and of the rule's owner are identity data:
     * each goes into the text only where core would show it to whoever reads the result
     * ({@see self::identity_value()}). A message to the user the rule is evaluated for shows them their own.
     *
     * @param evaluationcontext $context The context object.
     * @param string $parameters JSON string containing the parameters.
     * @param int|null $readerid Who reads the result: a user id, self::PUBLIC_READER for a public sink, or
     *     null for the user the rule is evaluated for (public for a generic rule).
     *
     * @return string The parameters with placeholders replaced by actual values.
     */
    public function replace_placeholders($context, $parameters, ?int $readerid = null) {
        $paramstoreplace = [];
        $placeholderstoreplace = [];
        $placeholders = self::get_placeholders(true);
        $idcreatedby = $context->get_rule()->get_createdby();
        $courseid = $context->get_courseid();
        $userid = $context->get_userid();

        if ($userid != notificationsagent::GENERIC_USERID) {
            $user = \core_user::get_user($userid, '*', MUST_EXIST);
        }

        if (!empty($courseid)) {
            $course = get_course($courseid);
        }

        if (!empty($idcreatedby)) {
            $createdbyuser = \core_user::get_user($idcreatedby, '*', MUST_EXIST);
        }

        $readerid ??= (int) $userid === notificationsagent::GENERIC_USERID ? self::PUBLIC_READER : (int) $userid;
        $coursecontext = !empty($courseid) ? \context_course::instance($courseid, IGNORE_MISSING) : null;
        $identity = static fn(?\stdClass $person, string $field): string => $person && $coursecontext
            ? self::identity_value($person, $field, $readerid, $coursecontext)
            : '';

        foreach ($placeholders as $placeholder) {
            if (strpos((string) $parameters, '{' . $placeholder . '}') !== false) {
                switch ($placeholder) {
                    case 'User_FirstName':
                        $paramstoreplace[] = isset($user->firstname) ? $user->firstname : '';
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'User_LastName':
                        $paramstoreplace[] = isset($user->lastname) ? $user->lastname : '';
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'User_Email':
                        $paramstoreplace[] = $identity($user ?? null, 'email');
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'User_Username':
                        $paramstoreplace[] = $identity($user ?? null, 'username');
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'User_Address':
                        $paramstoreplace[] = $identity($user ?? null, 'address');
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Course_Category_Name':
                        $paramstoreplace[] = \core_course_category::get($course->category)->name;
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Course_FullName':
                        $paramstoreplace[] = $course->fullname;
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Course_Url':
                        $paramstoreplace[] = new moodle_url('/course/view.php', [
                            'id' => $courseid,
                        ]);
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Teacher_FirstName':
                        $paramstoreplace[] = $createdbyuser->firstname;
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Teacher_LastName':
                        $paramstoreplace[] = $createdbyuser->lastname;
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Teacher_Email':
                        $paramstoreplace[] = $identity($createdbyuser ?? null, 'email');
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Teacher_Username':
                        $paramstoreplace[] = $identity($createdbyuser ?? null, 'username');
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Teacher_Address':
                        $paramstoreplace[] = $identity($createdbyuser ?? null, 'address');
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Current_time':
                        $paramstoreplace[] = date('d-m-Y h:i:s', $context->get_startdate() ?? notificationsagent::now());
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;

                    case 'Follow_Link':
                        $paramstoreplace[] = \local_notificationsagent\helper\helper::get_follow_link($context);
                        $placeholderstoreplace[] = '{' . $placeholder . '}';
                        break;
                }
            }
        }

        // Each value is put into the decoded strings in one pass and encoded again: spliced into the
        // JSON text, a quote or backslash in a name would break or rewrite the parameters, and a
        // value holding another placeholder would be expanded by a later pair.
        $decoded = json_decode((string) $parameters);
        if (empty($placeholderstoreplace) || $decoded === null) {
            return $parameters;
        }
        $map = array_combine($placeholderstoreplace, array_map('strval', $paramstoreplace));

        return json_encode(self::replace_in_strings($decoded, $map));
    }

    /**
     * One identity field of a user, as core would show it to a reader in a course; '' where core would not.
     *
     * The user reads their own. A public sink has no single reader, so it shows nobody's. Any other reader
     * sees the field when it is one of the site's identity fields they may see in the course: the
     * "showuseridentity" list, moodle/site:viewuseridentity, and moodle/course:viewhiddenuserfields for a
     * field in "hiddenuserfields" (mirrors \core_user\fields::get_identity_fields(), which asks the session's
     * user, and a rule runs in the cron). An e-mail address is also shown as the user's "maildisplay" lets core
     * show it (mirrors \core_user::get_user_details()): to everybody, to a participant of the course, or to a
     * reader holding moodle/course:useremail.
     *
     * @param \stdClass $person The user the field belongs to, a full record.
     * @param string $field 'email', 'username' or 'address'.
     * @param int $readerid The reader, or self::PUBLIC_READER.
     * @param \context_course $context The rule's course.
     * @return string
     */
    private static function identity_value(\stdClass $person, string $field, int $readerid, \context_course $context): string {
        global $CFG;

        $value = (string) ($person->{$field} ?? '');
        if ($value === '' || $readerid === self::PUBLIC_READER || $readerid < 0) {
            return '';
        }
        if ($readerid === (int) $person->id) {
            return $value;
        }

        $hidden = in_array($field, array_filter(explode(',', (string) ($CFG->hiddenuserfields ?? ''))), true);
        $identity = in_array($field, array_filter(explode(',', (string) ($CFG->showuseridentity ?? ''))), true)
            && has_capability('moodle/site:viewuseridentity', $context, $readerid)
            && (!$hidden || has_capability('moodle/course:viewhiddenuserfields', $context, $readerid));
        if ($identity) {
            return $value;
        }
        if ($field !== 'email' || $hidden) {
            return '';
        }
        $maildisplay = (int) ($person->maildisplay ?? \core_user::MAILDISPLAY_HIDE);
        if (
            $maildisplay === \core_user::MAILDISPLAY_EVERYONE
            || ($maildisplay === \core_user::MAILDISPLAY_COURSE_MEMBERS_ONLY && enrol_sharing_course($person, $readerid))
            || has_capability('moodle/course:useremail', $context, $readerid)
        ) {
            return $value;
        }

        return '';
    }

    /**
     * Replaces placeholders in every string of a decoded JSON value, in one pass.
     *
     * @param mixed $value A decoded JSON value.
     * @param array $map Placeholder to value.
     * @return mixed The value with its strings replaced.
     */
    private static function replace_in_strings($value, array $map) {
        if (is_string($value)) {
            return strtr($value, $map);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = self::replace_in_strings($item, $map);
            }
            return $value;
        }
        if (is_object($value)) {
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = self::replace_in_strings($item, $map);
            }
        }
        return $value;
    }

    /**
     * Hook to execute before deleting a rule: erases every row that names it, the rule row included.
     *
     * Conditions, actions, assignments, triggers, launched counts, cache and report rows go through
     * {@see rule_eraser::erase_rules()}, the one list every deletion door shares, so none leaves orphans.
     *
     * @return void
     */
    public function before_delete() {
        rule_eraser::erase_rules([(int) $this->get_id()]);
    }

    /**
     * Delete the rule and every row that names it.
     *
     * @return bool
     */
    public function delete() {
        $this->before_delete();
        $this->set_deleted(1);

        return true;
    }

    /**
     * Records a report entry in the database.
     *
     * This method inserts a new record into the 'notificationsagent_report' table with details
     * about a specific rule execution.
     *
     * @param int $ruleid The ID of the rule being reported.
     * @param int $userid The ID of the user for whom the rule is reported.
     * @param int $courseid The ID of the course related to the rule execution.
     * @param int $actionid The ID of the action triggered by the rule.
     * @param string $parameters JSON encoded string containing additional details about the action.
     * @param int $timeaccess The timestamp when the rule was executed.
     *
     * @throws \dml_exception If there is a problem executing the database operation.
     */
    public function record_report($ruleid, $userid, $courseid, $actionid, $parameters, $timeaccess) {
        global $DB;
        $params = [
            'ruleid' => $ruleid,
            'userid' => $userid,
            'courseid' => $courseid,
            'actionid' => $actionid,
            'actiondetail' => $parameters,
            'timestamp' => $timeaccess,
        ];
        $DB->insert_record('notificationsagent_report', $params);
    }

    /**
     * Get assigned contexts for the rule.
     *
     * This function retrieves all related contexts from the database
     * and organizes them into categories and courses based on their context type.
     *
     * @return array An associative array with keys 'category' and 'course',
     *               each containing an array of respective object IDs.
     */
    public function get_assignedcontext() {
        global $DB;

        $data = ['category' => [], 'course' => []];

        $results = $DB->get_records('notificationsagent_context', ['ruleid' => $this->id]);
        foreach ($results as $result) {
            if ($result->contextid == CONTEXT_COURSE) {
                $data['course'][] = $result->objectid;
            }
            if ($result->contextid == CONTEXT_COURSECAT) {
                $data['category'][] = $result->objectid;
            }
        }
        return $data;
    }

    /**
     * Save the form data by creating or updating the rule, and processing conditions, actions, and exceptions.
     *
     * @param stdClass $data Form data to be processed.
     */
    public function save_form($data) {
        global $DB;
        $this->rebuildqueued = false;
        $this->require_elements_allowed($data);
        $transaction = $DB->start_delegated_transaction();

        if ($this->is_new()) {
            $this->create($data);
        } else {
            $this->update($data);
        }

        if ($data->courseid != SITEID) {
            $this->record_save((int) $data->courseid);
        }
        $this->save_form_conditions_exceptions($data);
        $this->save_form_actions($data);
        if ($data->courseid != SITEID) {
            notificationsagent::schedule_left_out(self::create_instance($this->get_id()), (int) $data->courseid);
        }
        $transaction->allow_commit();

        notificationsagent::invalidate_conditions_cache();
    }

    /**
     * Save form data related to conditions or exceptions based on provided JSON configuration.
     *
     * @param stdClass $data Form data containing the conditions or exceptions.
     */
    private function save_form_conditions_exceptions($data) {
        global $USER;

        $courseid = $data->courseid;
        $context = context_course::instance($courseid);
        self::reset_isgeneric_cache($this->get_id());

        // If $USER has student role, only generate triggers for the user.
        if (
            has_capability(
                'local/notificationsagent:managecourserule',
                $context,
                $USER->id
            )
        ) {
            $students = notificationsagent::get_usersbycourse($context);
        } else {
            $students = [$USER];
        }

        $arraytimer = [];

        $elements = [];
        $fields = [
            editrule_form::FORM_JSON_CONDITION => notificationplugin::COMPLEMENTARY_CONDITION,
            editrule_form::FORM_JSON_EXCEPTION => notificationplugin::COMPLEMENTARY_EXCEPTION,
        ];
        foreach ($fields as $field => $complementary) {
            foreach (json_decode($data->{$field}, true) ?: [] as $idname => $value) {
                $elements[] = [$idname, $value['pluginname'], $value['action'], $complementary];
            }
        }
        // What goes, goes first: while an exception about each student is there, the dates beside it schedule nothing.
        $isdelete = fn(array $element): bool => $element[2] === editrule_form::FORM_JSON_ACTION_DELETE;
        $kept = array_filter($elements, fn(array $element): bool => !$isdelete($element));

        $changed = false;
        foreach ([...array_filter($elements, $isdelete), null, ...$kept] as $element) {
            if ($element === null) {
                $changed = $this->save_form_ac($data, $arraytimer, $students) || $changed;
                continue;
            }
            [$idname, $pluginname, $action, $complementary] = $element;
            $subplugin = notificationplugin::create_instance(
                $idname,
                notificationplugin::TYPE_CONDITION,
                $pluginname,
                $this->to_record()
            );
            if ($subplugin) {
                $subplugin->save($action, $data, $complementary, $arraytimer, $students);
                $changed = $changed || $subplugin->has_changed();
            }
        }

        // Before the course's own triggers are written with their new dates.
        if ($changed) {
            $this->wake_triggers();
        }

        // A course's date rule is due for everybody at once; its restriction, saved first, had answered for each student.
        if (
            has_capability('local/notificationsagent:managecourserule', $context, $USER->id)
            && self::restricts_audience($this->get_id())
        ) {
            $arraytimer = array_intersect_key($arraytimer, [notificationsagent::GENERIC_USERID => true]);
            $this->delete_cache_for_course((int) $courseid, true, ' AND userid > 0');
        }

        // Delete triggers from concrete courseid, only if not SITEID.
        if ($courseid != SITEID) {
            // Those of a hidden course stay, for nothing replaces them now: due, they wake the rule once the course is shown.
            if (notificationsagent::is_course_visible_for_rules($courseid)) {
                $this->delete_triggers($courseid);
            }
            if (!self::is_rule_generic($this->get_id())) {
                $token = notificationsagent::bump_rebuild_token($this->get_id(), $courseid);
                $this->delete_cache_for_course($courseid, true);
                self::queue_rebuild_triggers_task($this->get_id(), $courseid, $token);
                $this->rebuildqueued = true;
                return;
            }
        }

        $this->save_form_triggers($data, $arraytimer, $context);
    }

    /**
     * Save form data related to the 'ac' subplugin condition.
     *
     * @param stdClass $data Form data containing the conditions.
     * @param array $arraytimer For triggers.
     * @param array $students For triggers.
     * @return bool Whether the restriction changed
     */
    private function save_form_ac($data, &$arraytimer, $students) {
        // The form leaves the tree out for a user who may not write one ({@see self::availability_allowed()}): the
        // stored tree is kept as it is, neither cleared nor rewritten.
        if (!property_exists($data, editrule_form::FORM_JSON_AC)) {
            return false;
        }
        // A new rule or a clone has no row of its own yet; the clone's loaded tree is its source's row, which
        // stays with the source.
        $existing = $this->is_new() ? null : $this->get_ac();
        if (
            $subpluginac = notificationplugin::create_instance(
                $existing ? $existing->id : null,
                notificationplugin::TYPE_CONDITION,
                ac::NAME,
                $this->to_record()
            )
        ) {
            $action = $existing ? editrule_form::FORM_JSON_ACTION_UPDATE : editrule_form::FORM_JSON_ACTION_INSERT;
            $subpluginac->save($action, $data, notificationplugin::COMPLEMENTARY_CONDITION, $arraytimer, $students);

            return $subpluginac->has_changed();
        }

        return false;
    }

    /**
     * Save form data for triggers
     *
     * @param stdClass $data Form data containing the conditions.
     * @param array $arraytimer Form data containing the actions.
     * @param context_course $context Course context.
     */
    private function save_form_triggers($data, $arraytimer, $context) {
        global $USER;

        $courseid = $data->courseid;
        if ($courseid == SITEID) {
            return;
        }

        if (!notificationsagent::is_course_visible_for_rules($courseid)) {
            return;
        }

        if (!empty($arraytimer)) {
            $generictimer = $arraytimer[notificationsagent::GENERIC_USERID]["timer"] ?? null;
            $genericconditionid = $arraytimer[notificationsagent::GENERIC_USERID]["conditionid"] ?? null;
            unset($arraytimer[notificationsagent::GENERIC_USERID]);
            if (count($arraytimer) > 0) {
                foreach ($arraytimer as $studentid => $value) {
                    $timer = $generictimer > $value["timer"] ? $generictimer : $value["timer"];
                    $conditionid = $generictimer > $value["timer"] ? $genericconditionid : $value["conditionid"];

                    $insertdata[] = [
                        'userid' => $studentid,
                        'courseid' => $courseid,
                        'startdate' => $timer,
                        'conditionid' => $conditionid,
                        'ruleid' => $this->get_id(),
                    ];
                }
            } else {
                // If $USER has student role, only generate triggers for the user.
                if (
                    has_capability(
                        'local/notificationsagent:managecourserule',
                        $context,
                        $USER->id
                    )
                ) {
                    $studentid = notificationsagent::GENERIC_USERID;
                } else {
                    $studentid = $USER->id;
                }
                $insertdata[] = [
                    'userid' => $studentid,
                    'courseid' => $courseid,
                    'startdate' => $generictimer,
                    'conditionid' => $genericconditionid,
                    'ruleid' => $this->get_id(),
                ];
            }

            notificationsagent::set_time_trigger([], $insertdata);
        }
    }

    /**
     * Save form data related to actions based on the provided JSON configuration.
     *
     * @param stdClass $data Form data containing the actions.
     */
    private function save_form_actions($data) {
        $actions = $data->{editrule_form::FORM_JSON_ACTION};
        $array = json_decode($actions, true);
        if (!empty($array)) {
            foreach ($array as $idname => $value) {
                $pluginname = $value["pluginname"];
                $action = $value["action"];
                if (
                    $subplugin = notificationplugin::create_instance(
                        $idname,
                        notificationplugin::TYPE_ACTION,
                        $pluginname,
                        $this->to_record()
                    )
                ) {
                    $subplugin->save($action, $data);
                }
            }
        }
    }

    /**
     * Create the entity rule
     *
     * @param object $data Form data
     *
     * @return integer $id Rule id
     */
    public function create($data) {
        global $USER;

        $record = $this->to_record();
        $record->name = $data->title;
        $record->createdat = notificationsagent::now();
        $record->createdby = $USER->id;
        $record->template = $data->type;

        if (isset($data->timesfired) && !empty($data->timesfired)) {
            $record->timesfired = $data->timesfired;
        }
        if (isset($data->runtime_group)) {
            $record->runtime = self::get_runtime_database_format($data->runtime_group);
        }

        $this->save($record);
        $this->set_default_context($data->courseid);

        return $this->get_id();
    }

    /**
     * Create rule entry in the database
     *
     * @param object $record Rule object
     *
     * @return void
     */
    private function save($record) {
        global $DB;

        unset($record->id);
        $id = $DB->insert_record('notificationsagent_rule', $record);
        $this->set_id($id);
    }

    /**
     * Set the default context of a rule
     *
     * @param integer $courseid course id
     *
     * @return void
     */
    public function set_default_context($courseid) {
        global $DB;

        $record = new stdClass();
        $record->ruleid = $this->get_id();
        $record->contextid = CONTEXT_COURSE;
        $record->objectid = $courseid;

        $DB->insert_record('notificationsagent_context', $record);
    }

    /**
     * Get the main context of a rule
     *
     * @return integer $objectid Course ID
     */
    public function get_default_context() {
        global $DB;

        $data = $DB->get_records(
            'notificationsagent_context',
            ['ruleid' => $this->get_id(), 'contextid' => CONTEXT_COURSE],
            'id ASC',
            'id, objectid',
            0,
            1
        );

        return reset($data)->objectid ?? 0;
    }

    /**
     * Update rule entry in the database
     *
     * @param object $data Form data
     *
     * @return void
     */
    public function update($data) {
        global $DB, $USER;

        $this->set_name($data->title);

        $before = (int) $this->get_timesfired();
        if (!empty($data->timesfired)) {
            $this->set_timesfired($data->timesfired);
        } else {
            $this->set_timesfired(self::MINIMUM_EXECUTION);
        }
        $this->set_runtime(self::get_runtime_database_format($data->runtime_group));

        $record = new stdClass();
        $record->id = $this->get_id();
        $record->name = $this->get_name();
        $record->timesfired = $this->get_timesfired();
        $record->runtime = $this->get_runtime();

        if (!has_capability('local/notificationsagent:manageallrule', context_course::instance($data->courseid), $USER->id)) {
            $record->createdby = $USER->id;
        }

        $DB->update_record('notificationsagent_rule', $record);

        if ((int) $this->get_timesfired() > $before) {
            // Whom the rule had finished with stays finished, but in the course it is saved in.
            $DB->set_field_select(
                'notificationsagent_launched',
                'timesfired',
                $this->get_timesfired(),
                'ruleid = :ruleid AND courseid <> :courseid AND timesfired >= :before',
                ['ruleid' => $this->get_id(), 'courseid' => $data->courseid, 'before' => $before]
            );
        }
    }

    /**
     * Cloning one rule from another and converting it into a template
     *
     * @param integer $id Rule from which to clone
     *
     * @return void
     */
    public function clone($id) {
        global $DB;

        $fromrule = self::create_instance($id);
        $request = new stdClass();
        $request->id = $fromrule->get_id();
        $request->defaultrule = self::TEMPLATE_TYPE;
        $DB->update_record('notificationsagent_rule', $request);

        $record = new stdClass();
        $record->title = $fromrule->get_name();
        $record->type = self::TEMPLATE_TYPE;
        $record->courseid = SITEID;

        $torule = new rule();
        $torule->create($record);

        $torule->clone_conditions($fromrule->get_id());
        $torule->clone_actions($fromrule->get_id());

        notificationsagent::invalidate_conditions_cache();
    }

    /**
     * Cloning the conditions of a rule to another rule
     *
     * @param integer $id Rule from which to clone
     *
     * @return void
     */
    private function clone_conditions($id) {
        global $DB;

        $conditions = $DB->get_records(
            'notificationsagent_condition',
            ['ruleid' => $id],
            '',
            'pluginname, type, parameters, complementary'
        );
        foreach ($conditions as $condition) {
            $data = new stdClass();
            $data->ruleid = $this->get_id();
            $data->pluginname = $condition->pluginname;
            $data->type = $condition->type;
            $data->parameters = $condition->parameters;
            $data->complementary = $condition->complementary;
            $DB->insert_record('notificationsagent_condition', $data);
        }
    }

    /**
     * Cloning the actions of a rule to another rule
     *
     * @param integer $id Rule from which to clone
     *
     * @return void
     */
    private function clone_actions($id) {
        global $DB;

        $actions = $DB->get_records(
            'notificationsagent_action',
            ['ruleid' => $id],
            '',
            'pluginname, type, parameters'
        );
        foreach ($actions as $action) {
            $data = new stdClass();
            $data->ruleid = $this->get_id();
            $data->pluginname = $action->pluginname;
            $data->type = $action->type;
            $data->parameters = $action->parameters;
            $DB->insert_record('notificationsagent_action', $data);
        }
    }

    /**
     * Get the rules created in a site context
     *
     * @return array $data rules
     */
    private static function get_site_rules() {
        global $DB;

        $data = [];

        $sql = 'SELECT DISTINCT nr.id
                  FROM {notificationsagent_rule} nr
                  JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid AND nr.deleted = 0
                   AND nctx.contextid = :coursecontextid AND nctx.objectid = :siteid
        ';
        $data = $DB->get_records_sql($sql, [
            'coursecontextid' => CONTEXT_COURSE,
            'siteid' => SITEID,
        ]);

        return $data;
    }

    /**
     * Get all shared rules
     *
     * @return array $data rules
     */
    private static function get_shared_rules() {
        global $DB;

        $data = [];

        $sql = 'SELECT DISTINCT nr.id
                  FROM {notificationsagent_rule} nr
                 WHERE nr.shared = 0 AND nr.deleted = 0
        ';
        $data = $DB->get_records_sql($sql);

        return $data;
    }

    /**
     * Get all rules related to a given course
     *
     * @param int $courseid Course id
     * @param bool $notstudent Filter
     * @param int $ruleid Concrete ruleid
     * @param bool $notcatcontext Filter
     * @param bool $gettemplate Only rules, not templates (template = RULE_TYPE); ignored on the site course
     *
     * @return array $data rules
     */
    private static function get_course_rules(
        $courseid,
        $notstudent = false,
        $ruleid = null,
        $notcatcontext = true,
        $gettemplate = false
    ) {
        global $DB;
        $template = '';
        $data = [];

        if ($courseid != SITEID && $gettemplate) {
            $template = 'AND nr.template = 1';
        }

        $parents = helper::get_parents_categories_course($courseid);
        [$sqlparents, $params] = $DB->get_in_or_equal($parents, SQL_PARAMS_NAMED);

        $notstudentjoin = '';
        if ($notstudent) {
            $notstudentjoin = "JOIN {user} u ON nr.createdby = u.id AND u.suspended = 0 AND u.deleted = 0
                                JOIN {user_enrolments} ue ON ue.userid = u.id AND ue.status = 0
                                JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid = c.id AND e.status = 0
                                JOIN {role_assignments} ra ON ra.userid = u.id
                                JOIN {context} ct ON ct.id = ra.contextid AND ct.contextlevel = 50 AND ct.instanceid = c.id
                                JOIN {role} r ON r.id = ra.roleid AND r.archetype != 'student' ";
        }

        $ruleidwheresql1 = '';
        $ruleidwheresql2 = '';
        if (!is_null($ruleid)) {
            $ruleidwheresql1 = " AND nr.id = :ruleid1";
            $ruleidwheresql2 = " AND nr.id = :ruleid2";
            $params = [
                    'ruleid1' => $ruleid,
                    'ruleid2' => $ruleid,
                ] + $params;
        }

        $unioncatcontext = '';
        if ($notcatcontext) {
            $unioncatcontext =
                "UNION
            SELECT nr.id
              FROM {notificationsagent_rule} nr
              JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
               AND nctx.contextid = :categorycontextid AND nr.deleted = 0  $template
              JOIN {course_categories} cc ON nctx.objectid = cc.id
              JOIN {course} c ON cc.id = c.category
              $notstudentjoin
             WHERE cc.id $sqlparents
             $ruleidwheresql2";

            $params = [
                    'categorycontextid' => CONTEXT_COURSECAT,
                ] + $params;
        }

        $sql = "SELECT nr.id
                  FROM {notificationsagent_rule} nr
                  JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                   AND nctx.contextid = :coursecontextid  AND nr.deleted = 0  $template
                  JOIN {course} c ON nctx.objectid = c.id
                  $notstudentjoin
                 WHERE c.id = :coursecontext
                 $ruleidwheresql1
                 $unioncatcontext
        ";

        $params = [
                'coursecontextid' => CONTEXT_COURSE,
                'coursecontext' => $courseid,
            ] + $params;

        $data = $DB->get_records_sql($sql, $params);

        return $data;
    }

    /**
     * Get templates assigned to a course or parent categories.
     *
     *
     * @param int $courseid Course id
     *
     * @return array<int, stdClass> Rule id records keyed by id
     */
    private static function get_assigned_templates(int $courseid): array {
        global $DB;

        if ($courseid == SITEID) {
            return [];
        }

        $parents = helper::get_parents_categories_course($courseid);
        [$sqlparents, $params] = $DB->get_in_or_equal($parents, SQL_PARAMS_NAMED);

        $sql = "SELECT nr.id
                  FROM {notificationsagent_rule} nr
                  JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                   AND nctx.contextid = :coursecontextid AND nr.deleted = 0 AND nr.template = :templatecourse
                 WHERE nctx.objectid = :coursecontext
                 UNION
                SELECT nr.id
                  FROM {notificationsagent_rule} nr
                  JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                   AND nctx.contextid = :categorycontextid AND nr.deleted = 0 AND nr.template = :templatecat
                  JOIN {course_categories} cc ON nctx.objectid = cc.id
                 WHERE cc.id $sqlparents";

        $params = [
                'coursecontextid' => CONTEXT_COURSE,
                'coursecontext' => $courseid,
                'categorycontextid' => CONTEXT_COURSECAT,
                'templatecourse' => self::TEMPLATE_TYPE,
                'templatecat' => self::TEMPLATE_TYPE,
            ] + $params;

        return $DB->get_records_sql($sql, $params);
    }

    /**
     * Get the rules forced related to a given course.
     *
     * @param int $courseid The course ID.
     * @param int $forced (optional) The forced value. Default is 0.
     *
     * @return array The data containing the rules.
     */
    private static function get_course_rules_forced($courseid, $forced = 0) {
        global $DB;

        $data = [];

        $parents = helper::get_parents_categories_course($courseid);
        [$sqlparents, $params] = $DB->get_in_or_equal($parents, SQL_PARAMS_NAMED);

        $sql = "SELECT nr.id
                  FROM {notificationsagent_rule} nr
                  JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                   AND nctx.contextid = :coursecontextid AND nr.deleted = 0
                 WHERE nctx.objectid = :coursecontext
                   AND nr.forced = :forcedcourse
                 UNION
                SELECT nr.id
                  FROM {notificationsagent_rule} nr
                  JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                   AND nctx.contextid = :categorycontextid AND nr.deleted = 0
                  JOIN {course_categories} cc ON nctx.objectid = cc.id
                 WHERE cc.id $sqlparents
                   AND nr.forced = :forcedcat
        ";

        $params = [
                'coursecontextid' => CONTEXT_COURSE,
                'coursecontext' => $courseid,
                'categorycontextid' => CONTEXT_COURSECAT,
                'forcedcourse' => $forced,
                'forcedcat' => $forced,
            ] + $params;

        $data = $DB->get_records_sql($sql, $params);

        return $data;
    }

    /**
     * Get the owner rules in a course
     *
     * @param integer $courseid Course id
     *
     * @return array $data rules
     */
    private static function get_owner_rules_by_course($courseid) {
        global $DB, $USER;
        $template = '';
        if ($courseid != SITEID) {
            $template = 'AND nr.template = 1';
        }
        $data = [];

        $sql = "SELECT nr.id
                  FROM {notificationsagent_rule} nr
                  JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                   AND nctx.contextid = :coursecontextid AND nctx.objectid = :objectid
                  AND nr.deleted = 0 $template
                 WHERE nr.createdby = :createdby
              ORDER BY nr.status, nr.createdat ASC
       ";
        $data = $DB->get_records_sql($sql, [
            'coursecontextid' => CONTEXT_COURSE,
            'objectid' => $courseid,
            'createdby' => $USER->id,
        ]);

        return $data;
    }

    /**
     * Get all owner rules.
     *
     * @return array An array containing the owner rules.
     */
    private static function get_owner_rules() {
        global $DB, $USER;

        $data = [];

        $sql = 'SELECT nr.id
                  FROM {notificationsagent_rule} nr
                 WHERE nr.createdby = :createdby AND nr.deleted = 0
        ';
        $data = $DB->get_records_sql($sql, [
            'createdby' => $USER->id,
        ]);

        return $data;
    }

    /**
     * Get all rules.
     *
     * @return array An array containing all rules.
     */
    private static function get_all_rules() {
        global $DB;

        $data = [];

        $sql = 'SELECT nr.id
                  FROM {notificationsagent_rule} nr
                 WHERE nr.deleted = 0
        ';
        $data = $DB->get_records_sql($sql);

        return $data;
    }

    /**
     * Get if the record is of rule or template type
     *
     * @return string $data Rule or template
     */
    public function get_type() {
        return self::RULE_TYPES[$this->get_template()];
    }

    /**
     * Check if a rule is created from a template based on the course and context
     *
     * @param int $courseid The course ID to check the rule against
     * @param context $context The context in which to check the capability
     *
     * @return bool True if the rule uses a template, False otherwise
     */
    public function is_use_template($courseid, $context) {
        return
            $courseid != SITEID
            && has_capability('local/notificationsagent:managecourserule', $context)
            && !$this->get_template();
    }

    /**
     * Check if a rule can be shared
     *
     * @return bool $data Is it the owner?
     */
    public function can_share() {
        $context = context_course::instance((int) $this->get_default_context(), IGNORE_MISSING);

        return $context && $this->allows($context, self::EFFECT_SHARE);
    }

    /**
     * Check if the rule has a context other than the default one
     *
     * @return bool $hascontext Is there any other context?
     */
    public function has_context() {
        global $DB;

        $hascontext = false;

        $sql = 'SELECT nctx.id as ctxid, nr.id
                  FROM {notificationsagent_rule} nr
                  JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                   AND (nctx.contextid != :contextid OR nctx.objectid != :objectid)
                   AND nr.id = :id
        ';
        $data = $DB->get_records_sql($sql, [
            'contextid' => CONTEXT_COURSE,
            'objectid' => $this->get_default_context(),
            'id' => $this->get_id(),
        ]);

        if ($data) {
            $hascontext = true;
        }

        return $hascontext;
    }

    /**
     * Check if a rule can be deleted
     *
     * @return bool $hasdelete Is it the owner, or the administrator?
     */
    public function can_delete() {
        $context = context_course::instance((int) $this->get_default_context(), IGNORE_MISSING);

        return $context && $this->allows($context, self::EFFECT_DELETE);
    }

    /**
     * Returns the human format of a rule's runtime
     *
     * @return integer $data Time in days, hours and minutes
     */
    public function get_runtime_format() {
        return \local_notificationsagent\helper\helper::to_human_format($this->get_runtime());
    }

    /**
     * Returns the seconds of a rule's runtime
     *
     * @param array $runtime Time in days, hours and minutes
     *
     * @return integer $data Seconds
     */
    private static function get_runtime_database_format($runtime) {
        $days = trim($runtime['runtime_days']);
        $hours = trim($runtime['runtime_hours']);
        $minutes = trim($runtime['runtime_minutes']);
        if (!empty($days) || !empty($hours) || !empty($minutes)) {
            $data = \local_notificationsagent\helper\helper::to_seconds_format([
                'days' => $days,
                'hours' => $hours,
                'minutes' => $minutes,
            ]);
        } else {
            $data = \local_notificationsagent\helper\helper::to_seconds_format(['days' => self::MINIMUM_RUNTIME]);
        }

        return $data;
    }

    /**
     * How often the rule has gone out for a user, or for the course as a whole, and when it last did.
     *
     * One that goes out for the whole course counts for everybody it reaches too ({@see self::set_launched()}), so an edit
     * that has it evaluated student by student, or the reverse, starts nobody's count or interval again.
     *
     * @param int $courseid Course id
     * @param int $userid User id, or everybody at once
     * @return int[] How often, and when
     */
    public function get_history(int $courseid, int $userid): array {
        global $DB;

        $launched = $DB->get_record('notificationsagent_launched', [
            'ruleid' => $this->get_id(),
            'courseid' => $courseid,
            'userid' => $userid,
        ], 'timesfired, timemodified');

        return $launched ? [(int) $launched->timesfired, (int) $launched->timemodified] : [0, 0];
    }

    /**
     * Whether a rule for the whole course went out there without a student ({@see self::went_out_without()}).
     *
     * @param int $courseid Course id
     * @param int $userid The student
     * @return bool
     */
    public function owes(int $courseid, int $userid): bool {
        return (bool) $this->went_out_without($courseid, [$userid]);
    }

    /**
     * Of some students, those a rule for the whole course went out there without, and who were told nothing since.
     *
     * Who came late is told once of all they missed, so counting is not enough: it has to have gone out after that.
     *
     * With no count of the course's, an edit or an upgrade made it one: it went out if anybody was written to.
     *
     * @param int $courseid Course id
     * @param int[] $userids Students
     * @return int[]
     */
    public function went_out_without(int $courseid, array $userids): array {
        global $DB;

        [$wentout, $latest] = $this->get_history($courseid, notificationsagent::GENERIC_USERID);
        $rule = [$this->get_id(), $courseid];
        $began = null;
        $without = [];
        foreach (array_chunk($userids, 1000) as $chunk) {
            [$usersql, $params] = $DB->get_in_or_equal($chunk);
            $sent = $DB->get_records_select(
                'notificationsagent_launched',
                "ruleid = ? AND courseid = ? AND userid {$usersql}",
                [...$rule, ...$params],
                '',
                'userid, timesfired, timemodified'
            );
            foreach ($chunk as $userid) {
                [$times, $last] = [(int) ($sent[$userid]->timesfired ?? 0), (int) ($sent[$userid]->timemodified ?? 0)];
                if ($wentout || $times) {
                    $missed = $times < $wentout && $last < $latest;
                } else {
                    $select = 'ruleid = ? AND courseid = ? AND timesfired > 0';
                    $missed = $began ??= $DB->record_exists_select('notificationsagent_launched', $select, $rule);
                }
                if ($missed) {
                    $without[] = (int) $userid;
                }
            }
        }

        return $without;
    }

    /**
     * The date the rule's new content has in a course, for whoever has none of their own.
     *
     * @param int $courseid Course id
     * @return \stdClass|null The condition that recorded the latest, and when; null for a rule about none, or while there is none
     */
    public function get_content_date(int $courseid): ?\stdClass {
        global $DB;

        $content = array_filter(
            $this->get_conditions(),
            fn($condition) => $condition->tells() === notificationconditionplugin::TELLS_CONTENT
        );
        if (!$content) {
            return null;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map(fn($condition) => $condition->get_id(), $content));
        $latest = $DB->get_records_select(
            'notificationsagent_cache',
            "conditionid {$insql} AND courseid = ?",
            [...$params, $courseid],
            'startdate DESC, id DESC',
            'id, conditionid, startdate',
            0,
            1
        );

        return reset($latest) ?: null;
    }

    /**
     * When the rule was last saved in the editor of a course.
     *
     * @param int $courseid Course id
     * @return int 0 for never
     */
    public function get_time_saved(int $courseid): int {
        return $this->get_history($courseid, self::SAVED_USERID)[1];
    }

    /**
     * Remember that the rule was saved in a course: what it has to tell is due there again, however old.
     *
     * Whom an edit elsewhere had left finished ({@see self::update()}) gets the turns they have not had.
     *
     * @param int $courseid Course id
     * @return void
     */
    private function record_save(int $courseid): void {
        global $DB;

        $course = ['ruleid' => $this->get_id(), 'courseid' => $courseid];
        $nobodys = $course + ['userid' => self::SAVED_USERID];
        if ($DB->record_exists('notificationsagent_launched', $nobodys)) {
            $DB->set_field('notificationsagent_launched', 'timemodified', notificationsagent::now(), $nobodys);
        } else {
            $DB->insert_record('notificationsagent_launched', (object) ($nobodys + [
                'timesfired' => 0,
                'timecreated' => notificationsagent::now(),
                'timemodified' => notificationsagent::now(),
            ]));
        }

        // The actions of one firing have its time.
        $sent = array_map('intval', $DB->get_records_sql_menu(
            'SELECT r.userid, COUNT(DISTINCT r.timestamp)
               FROM {notificationsagent_report} r
              WHERE r.ruleid = :ruleid AND r.courseid = :courseid
           GROUP BY r.userid',
            $course
        ));
        if (!$sent) {
            return;
        }
        $sent[notificationsagent::GENERIC_USERID] = max($sent);
        foreach ($DB->get_records('notificationsagent_launched', $course, '', 'id, userid, timesfired') as $launched) {
            if ($launched->timesfired > ($sent[$launched->userid] ?? PHP_INT_MAX)) {
                $DB->set_field('notificationsagent_launched', 'timesfired', $sent[$launched->userid], ['id' => $launched->id]);
            }
        }
    }

    /**
     * Whether the interval since the rule last went out for the evaluated user goes on; their trigger then waits for its end.
     *
     * A save drops the row that marks the interval, and the trigger may be the whole course's: the firings remember it.
     *
     * @param evaluationcontext $context The context
     * @return bool
     */
    public function waits_for_interval(evaluationcontext $context): bool {
        [$times, $last] = $this->get_history((int) $context->get_courseid(), (int) $context->get_userid());
        $resumes = $last + (int) $this->get_runtime();
        if (!$times || $resumes <= notificationsagent::now()) {
            return false;
        }
        $this->replace_trigger($context, [
            'startdate' => $resumes,
            'ruleoff' => $last,
            'conditionid' => $context->get_triggercondition(),
        ]);

        return true;
    }

    /**
     * Ask again about the evaluated student when the course begins, if it has not: it is too early for them, not too late.
     *
     * The class is asked by the nightly tasks. Somebody who joined after the rule went out has nothing else that asks.
     *
     * @param evaluationcontext $context The context
     * @return void
     */
    public function wait_for_course(evaluationcontext $context): void {
        $begins = (int) helper::get_course_dates((int) $context->get_courseid())->startdate;
        if ($begins > notificationsagent::now()) {
            $this->replace_trigger($context, ['startdate' => $begins, 'conditionid' => $context->get_triggercondition()]);
        }
    }

    /**
     * Of some students, those the rule may write to now: not as often as it goes out yet, nor within its interval.
     *
     * @param int $courseid Course id
     * @param array $students Users keyed by id
     * @return array Users keyed by id
     */
    public function filter_reachable(int $courseid, array $students): array {
        global $DB;

        if (!$students) {
            return [];
        }
        $held = $DB->get_fieldset_select(
            'notificationsagent_launched',
            'userid',
            'ruleid = :ruleid AND courseid = :courseid AND userid > 0 AND timesfired > 0
             AND (timesfired >= :timesfired OR timemodified > :since)',
            [
                'ruleid' => $this->get_id(),
                'courseid' => $courseid,
                'timesfired' => $this->get_timesfired(),
                'since' => notificationsagent::now() - (int) $this->get_runtime(),
            ]
        );

        return array_diff_key($students, array_flip($held));
    }

    /**
     * Go on for the course as a whole from where the rule is with its students, none of whom may be written to now.
     *
     * @param evaluationcontext $context The context, for the course as a whole
     * @param array $students Users keyed by id
     * @return void
     */
    public function join_class(evaluationcontext $context, array $students): void {
        global $DB;

        $course = ['ruleid' => $this->get_id(), 'courseid' => $context->get_courseid()];
        $going = array_filter(
            $DB->get_records('notificationsagent_launched', $course, '', 'userid, timesfired, timemodified'),
            fn($launched) => isset($students[$launched->userid]) && $launched->timesfired < $this->get_timesfired()
        );
        if (!$going) {
            return;
        }
        $generic = $course + ['userid' => notificationsagent::GENERIC_USERID];
        [$times] = $this->get_history((int) $context->get_courseid(), notificationsagent::GENERIC_USERID);
        $DB->delete_records('notificationsagent_launched', $generic);
        $DB->insert_record('notificationsagent_launched', (object) ($generic + [
            'timesfired' => max($times, min(array_column($going, 'timesfired'))),
            'timecreated' => notificationsagent::now(),
            'timemodified' => min(array_column($going, 'timemodified')),
        ]));
        $this->waits_for_interval($context);
    }

    /**
     * Have the students that a firing for the whole course left out, their own interval going on, told when it ends.
     *
     * They came late, or an edit made the rule the course's after it had gone out student by student.
     *
     * @param int $courseid Course id
     * @param array $students Users keyed by id
     * @return void
     */
    public function schedule_held(int $courseid, array $students): void {
        if (!$students || !$elements = $this->get_conditions() ?: $this->get_exceptions()) {
            return;
        }
        foreach (array_keys($students) as $userid) {
            if ($this->owes($courseid, $userid)) {
                [, $last] = $this->get_history($courseid, $userid);
                $owner = ['userid' => $userid, 'courseid' => $courseid, 'ruleid' => $this->get_id()];
                notificationsagent::set_time_trigger(
                    ['(userid = ? AND courseid = ? AND ruleid = ?)'],
                    [$owner + [
                        'startdate' => $last + (int) $this->get_runtime(),
                        'ruleoff' => $last,
                        'conditionid' => reset($elements)->get_id(),
                    ]],
                    array_values($owner)
                );
            }
        }
    }

    /**
     * Count one firing for the evaluated user, or for the course as a whole and for each student it reached.
     *
     * @param evaluationcontext $context The context in which the rule is being evaluated.
     * @param int[] $reached The students a firing for the whole course reached
     *
     * @return void
     */
    public function set_launched($context, array $reached = []) {
        global $DB;

        $now = notificationsagent::now();
        $course = ['ruleid' => $this->get_id(), 'courseid' => $context->get_courseid()];
        foreach (array_chunk([(int) $context->get_userid(), ...$reached], 1000) as $userids) {
            [$usersql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            $select = 'ruleid = :ruleid AND courseid = :courseid AND userid ' . $usersql;
            $counted = $DB->get_fieldset_select('notificationsagent_launched', 'userid', $select, $course + $params);
            $DB->execute(
                "UPDATE {notificationsagent_launched} SET timesfired = timesfired + 1, timemodified = :now WHERE {$select}",
                ['now' => $now] + $course + $params
            );
            $DB->insert_records('notificationsagent_launched', array_map(fn(int $userid): array => $course + [
                'userid' => $userid,
                'timesfired' => self::MINIMUM_EXECUTION,
                'timecreated' => $now,
                'timemodified' => $now,
            ], array_values(array_diff($userids, $counted))));
        }
    }

    /**
     * Check if the rule has been launched the maximum number of times given a course and userids.
     *
     * @param integer $courseid Course identifier
     * @param int $ruleid Id of rule
     * @param int $timesfired Fired times
     * @param array $userids Users identifiers
     *
     * @return array  $users    Has the rule been launched the max. number of times by each user?
     */
    public static function get_limit_reached_by_users($courseid, $ruleid, $timesfired, $userids = []) {
        global $DB;

        if (empty($userids)) {
            return [];
        }

        $users = array_fill_keys($userids, false);
        foreach (array_chunk($userids, 1000) as $chunk) {
            [$launchedsql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED);
            $params = ['ruleid' => $ruleid, 'courseid' => $courseid, 'timesfired' => $timesfired] + $params;
            $reached = $DB->get_fieldset_select(
                'notificationsagent_launched',
                'userid',
                "ruleid = :ruleid AND courseid = :courseid AND timesfired >= :timesfired AND userid {$launchedsql}",
                $params
            );
            $users = array_replace($users, array_fill_keys($reached, true));
        }

        return $users;
    }

    /**
     * Rejects the request to share a rule to all
     *
     * @param int $id Rule ID
     *
     * @return void
     */
    public function reject_share_rule($id) {
        global $DB;

        $request = new \stdClass();

        $request->id = $id;
        $request->shared = self::UNSHARED_RULE;
        $request->defaultrule = self::RULE_TYPE;
        $DB->update_record('notificationsagent_rule', $request);
    }

    /**
     * Get if rule is deleted
     *
     * @return int
     */
    public function get_deleted(): int {
        return $this->deleted;
    }

    /**
     * Set rule as deleted
     *
     * @param int $deleted
     */
    public function set_deleted(int $deleted): void {
        $this->deleted = $deleted;
    }

    /**
     * Order rules by field
     *
     * @param array $rules
     * @param string $field Field order by.
     * @param int $desc Desc or Asc.
     * @param int $courseid
     *
     * @return array
     */
    public static function order_rules_by_field($rules, $field, $desc, $courseid) {
        if ($field == "broken") {
            usort($rules, function ($a, $b) use ($courseid) {
                if ($a->validation($courseid) && !$b->validation($courseid)) {
                    return 1;
                } else if (!$a->validation($courseid) && $b->validation($courseid)) {
                    return -1;
                } else {
                    return 0;
                }
            });
        } else {
            if ($desc == 1) {
                usort($rules, function ($a, $b) use ($field, $courseid) {
                    if ($b->$field - $a->$field == 0) {
                        if ($a->validation($courseid) && !$b->validation($courseid)) {
                            return -1;
                        } else if (!$a->validation($courseid) && $b->validation($courseid)) {
                            return 1;
                        } else {
                            return 0;
                        }
                    }
                    return $b->$field - $a->$field;
                });
            } else {
                usort($rules, function ($a, $b) use ($field, $courseid) {
                    if ($b->$field - $a->$field == 0) {
                        if ($a->validation($courseid) && !$b->validation($courseid)) {
                            return -1;
                        } else if (!$a->validation($courseid) && $b->validation($courseid)) {
                            return 1;
                        } else {
                            return 0;
                        }
                    }
                    return $a->$field - $b->$field;
                });
            }
        }

        return $rules;
    }

    /**
     * Return username and coursename by rule.
     *
     * @return array
     */
    public function get_coursename_and_username_by_rule() {
        $username = $this->get_owner();
        $data = [];
        if ($coursename = get_course($this->get_default_context())) {
            // Plain text: the string is escaped once where it is printed, in an attribute as in a card.
            $data = [
                'username' => $username,
                'coursename' => format_string(
                    $coursename->shortname,
                    true,
                    ['context' => context_course::instance((int) $coursename->id), 'escape' => false]
                ),
            ];
            return get_string('cardsharedby', 'local_notificationsagent', $data);
        }
        return '';
    }

    /**
     * Get the owner of the rule
     *
     * @return string $owner owner's fullname, or the deleted-user label once the account is deleted
     */
    public function get_owner() {
        $owner = \core_user::get_user((int) $this->get_createdby());
        if (!$owner || !empty($owner->deleted)) {
            return get_string('deletedowner', 'local_notificationsagent');
        }

        return fullname($owner);
    }

    /**
     * Get the capabilities of the rule.
     *
     * @param int $courseid The course id.
     *
     * @return array $capabilities The capabilities of the rule.
     */
    public function get_card_options($courseid) {
        global $USER;

        $context = \context_course::instance($courseid);
        $isownrule = $this->get_createdby() == $USER->id;
        $hasmanagecourserule = has_capability('local/notificationsagent:managecourserule', $context);

        $capabilities = $isownrule || $hasmanagecourserule
            ? \local_notificationsagent\helper\helper::get_capabilities($context)
            : \local_notificationsagent\helper\helper::get_default_capabilities($context);
        // The card of a required rule shows its link disabled; another rule offers no edit the editor would refuse.
        if (
            !empty($capabilities['edit'])
            && (int) $this->get_forced() !== self::FORCED_RULE
            && (int) $this->get_template() === self::RULE_TYPE
            && !$this->allows($context, self::EFFECT_MANAGE)
        ) {
            $capabilities['edit'] = false;
        }

        return $capabilities;
    }

    /**
     * Whether a rule that fires more than once lacks the runtime between two firings.
     *
     * The rule of editrule_form::validation(), asked by every door that sets the firing count: the form and
     * the import ({@see \local_notificationsagent\form\import_form::import_rule()}).
     *
     * @param mixed $timesfired The firing count, as posted.
     * @param mixed $runtimegroup The runtime group, as posted: runtime_days, runtime_hours and runtime_minutes.
     * @return bool
     */
    public static function runtime_missing($timesfired, $runtimegroup): bool {
        if (!is_numeric($timesfired) || $timesfired <= 1) {
            return false;
        }
        $runtimegroup = is_array($runtimegroup) ? $runtimegroup : [];

        return empty($runtimegroup['runtime_days']) && empty($runtimegroup['runtime_hours'])
            && empty($runtimegroup['runtime_minutes']);
    }

    /**
     * Check permission to access to rule.
     *
     * Kept for the upstream API; the decision is {@see self::require_editor_allowed()}'s.
     *
     * @param \context $context The page context (unused: the course decides it).
     * @param int $courseid The course the page acts in.
     * @return bool True; a refusal throws.
     * @throws \moodle_exception nopermissions
     */
    public function check_permission($context, $courseid) {
        self::require_editor_allowed(
            context_course::instance($courseid),
            $this->ruleaction,
            $this->get_id(),
            (int) $this->get_template()
        );
        return true;
    }

    /**
     * The exception every refusal of a rule door throws, a missing or deleted rule included.
     *
     * @param string $capability The capability named in the message.
     * @return \moodle_exception
     */
    private static function refusal(string $capability): \moodle_exception {
        return new \moodle_exception('nopermissions', '', '', get_capability_string($capability));
    }

    /**
     * Whether the plugin is open to the current user in a course.
     *
     * The setting "disable_user_use" closes the plugin to everybody who cannot manage the course's
     * rules. Every page, web service and form asks it through {@see self::require_use_allowed()}, and
     * the course navigation through this predicate.
     *
     * @param \context $context The course context.
     * @param int|null $userid The user; null for the current user.
     * @return bool
     */
    public static function use_allowed(\context $context, ?int $userid = null): bool {
        if (!get_config('local_notificationsagent', 'disable_user_use')) {
            return true;
        }
        return has_capability('local/notificationsagent:managecourserule', $context, $userid);
    }

    /**
     * Whether a user may give a rule an availability tree in a course, and have it evaluated.
     *
     * Core's availability editor lists every group, grade item, activity and profile field of the
     * course to whoever opens it, and a tree evaluated for its owner answers for hidden grades and
     * hidden profile fields; so only somebody who manages the course's rules may write one, and only
     * while the site has availability on and the 'ac' condition is enabled. The rule form, the save,
     * the restore and the condition's evaluation all ask this.
     *
     * @param \context_course $context The rule's course.
     * @param int|null $userid The user; null for the current user.
     * @return bool
     */
    public static function availability_allowed(\context_course $context, ?int $userid = null): bool {
        global $CFG;

        if (empty($CFG->enableavailability)) {
            return false;
        }
        $enabled = \core_plugin_manager::instance()->get_enabled_plugins('notificationscondition') ?? [];
        if (!isset($enabled[ac::NAME])) {
            return false;
        }

        return has_capability('local/notificationsagent:managecourserule', $context, $userid);
    }


    /**
     * Whether a user may enter a course as one of its participants or as staff looking in.
     *
     * A course role outlives a suspended or ended enrolment, so a capability asked alone stays true for a
     * teacher who has lapsed, and the student of a hidden course keeps theirs. A door core opens without
     * require_login() for the course (the report download) asks this beside the capability. Not
     * can_access_course() in any form: it grants temporary guest access wherever a guest method has no password.
     * The site course admits every user, as core's is_enrolled() does there.
     *
     * @param \context_course $context The course.
     * @param int|null $userid The user; null for the current user.
     * @return bool
     */
    public static function viewer_may_enter(\context_course $context, ?int $userid = null): bool {
        global $DB;

        $visible = (int) $DB->get_field('course', 'visible', ['id' => $context->instanceid]);
        if (!$visible && !has_capability('moodle/course:viewhiddencourses', $context, $userid)) {
            return false;
        }
        return is_viewing($context, $userid) || is_enrolled($context, $userid, '', true);
    }

    /**
     * Whether a rule's owner may still act in the course in the rule's name when the rule runs, not when it was saved.
     *
     * The account must be there (not deleted, suspended or set to "nologin"). A role held in the course outlives a
     * suspended or ended enrolment, so an owner whose right comes only from the course must also be an active
     * participant of it; one who holds it above the course (a category manager, the administrator) needs no
     * enrolment. The conditions and the actions that run in the owner's name both ask this, so the two cannot
     * drift apart.
     *
     * @param int $ownerid The rule's owner.
     * @param \context_course $coursecontext The course the rule runs in.
     * @param callable $holdsabove Receives the course's parent context, answers whether the owner holds the right there.
     * @return bool
     */
    public static function owner_is_live_in_course(int $ownerid, \context_course $coursecontext, callable $holdsabove): bool {
        $owner = $ownerid > 0 ? \core_user::get_user($ownerid, 'id, deleted, suspended, auth') : false;
        if (!$owner || !empty($owner->deleted) || !empty($owner->suspended) || $owner->auth === 'nologin') {
            return false;
        }

        return $holdsabove($coursecontext->get_parent_context()) || is_enrolled($coursecontext, $ownerid, '', true);
    }

    /**
     * Refuses a user to whom the plugin is closed in a course ({@see self::use_allowed()}).
     *
     * @param \context $context The course context.
     * @throws \moodle_exception nopermissions
     */
    public static function require_use_allowed(\context $context): void {
        if (!self::use_allowed($context)) {
            throw self::refusal('local/notificationsagent:managecourserule');
        }
    }

    /**
     * The course context a door that receives only a rule id acts in: the rule's own course.
     *
     * @param int $ruleid The rule id.
     * @return context_course|null Null for a missing or deleted rule, or one with no course, which
     *     {@see self::require_manage_allowed()} refuses as it refuses a forbidden one.
     */
    public static function get_rule_course_context(int $ruleid): ?context_course {
        global $DB;

        if (!$DB->record_exists('notificationsagent_rule', ['id' => $ruleid, 'deleted' => 0])) {
            return null;
        }
        $rule = new self($ruleid, self::RULE_TYPE, self::RULE_ONLY);
        $context = context_course::instance((int) $rule->get_default_context(), IGNORE_MISSING);

        return $context ?: null;
    }

    /**
     * Refuses a user who may not have an effect on a rule in a course, and returns the rule.
     *
     * The one decision behind every door that takes a rule id (the pages, the web services, the
     * editing form): the plugin is open to the user ({@see self::use_allowed()}), the door's
     * capability is held in the course, the rule exists and is not deleted, the rule belongs to the
     * course (assigned to it or to a category above it; the site course for site rules and offers),
     * and the user owns it or holds the right the effect asks for ({@see self::allows()}); an owner
     * may read their rule from any course. A missing rule and a forbidden one get the same exception.
     *
     * @param \context|null $context The course context the door acts in.
     * @param int $ruleid The rule id, a key only.
     * @param string|null $capability The door's capability, asked in $context.
     * @param string $effect One of the EFFECT_* constants.
     * @param string $ruleaction How much of the rule to load (RULE_ONLY, RULE_ADD, RULE_EDIT, RULE_CLONE).
     * @param int $type Template flag of the copy, for RULE_CLONE only.
     * @return rule The rule, loaded with $ruleaction.
     * @throws \moodle_exception nopermissions
     */
    public static function require_manage_allowed(
        ?\context $context,
        int $ruleid,
        ?string $capability,
        string $effect = self::EFFECT_MANAGE,
        string $ruleaction = self::RULE_ONLY,
        int $type = self::RULE_TYPE
    ): rule {
        global $DB, $USER;

        $refusal = self::refusal($capability ?? 'local/notificationsagent:managecourserule');
        if (!$context instanceof context_course) {
            throw $refusal;
        }
        self::require_use_allowed($context);
        if ($capability !== null && !has_capability($capability, $context)) {
            throw $refusal;
        }
        if (!$DB->record_exists('notificationsagent_rule', ['id' => $ruleid, 'deleted' => 0])) {
            throw $refusal;
        }
        $rule = new self($ruleid, $type, $ruleaction);
        if (!$rule->allows($context, $effect)) {
            throw $refusal;
        }
        if ($ruleaction === self::RULE_CLONE) {
            // The copy is the cloner's rule ({@see self::create()}), so its elements are judged against the cloner.
            $rule->set_createdby((int) $USER->id);
        }

        return $rule;
    }

    /**
     * Refuses a user who may not create a rule or a template in a course.
     *
     * The plugin is open to them, they hold createrule in the course, and a template is created on
     * the site course only (templates reach courses by assignment) by a user who manages the site's
     * rules: a template assigned to a category runs in every course of it. A plain rule on the site
     * course needs no more than createrule.
     *
     * @param \context $context The course context.
     * @param int $type self::RULE_TYPE or self::TEMPLATE_TYPE.
     * @throws \moodle_exception nopermissions
     */
    public static function require_create_allowed(\context $context, int $type): void {
        $refusal = self::refusal('local/notificationsagent:createrule');
        if (!$context instanceof context_course) {
            throw $refusal;
        }
        self::require_use_allowed($context);
        if (!has_capability('local/notificationsagent:createrule', $context)) {
            throw $refusal;
        }
        if ($type === self::RULE_TYPE) {
            return;
        }
        if (
            $type !== self::TEMPLATE_TYPE
            || (int) $context->instanceid !== (int) SITEID
            || !has_capability('local/notificationsagent:managesiterule', $context)
        ) {
            throw $refusal;
        }
    }

    /**
     * Refuses a user who may not open the rule editor for an action, and returns the rule to edit.
     *
     * The decision of editrule.php: a new rule (no id) is a creation; an edit manages the rule; a
     * clone creates a rule from one the user may read in the course. Any other action, or an id
     * given with "add", is refused.
     *
     * @param \context $context The course context the editor acts in.
     * @param string $action self::RULE_ADD, self::RULE_EDIT or self::RULE_CLONE.
     * @param int|null $ruleid The rule id, a key only.
     * @param int $type Template flag of a new rule or a clone.
     * @return rule
     * @throws \moodle_exception nopermissions
     */
    public static function require_editor_allowed(\context $context, string $action, ?int $ruleid, int $type): rule {
        if ($action === self::RULE_ADD && empty($ruleid)) {
            self::require_create_allowed($context, $type);
            return new self(null, $type);
        }
        if ($action === self::RULE_EDIT && !empty($ruleid)) {
            return self::require_manage_allowed(
                $context,
                $ruleid,
                'local/notificationsagent:editrule',
                self::EFFECT_MANAGE,
                self::RULE_EDIT
            );
        }
        if ($action === self::RULE_CLONE && !empty($ruleid)) {
            self::require_create_allowed($context, $type);
            return self::require_manage_allowed(
                $context,
                $ruleid,
                'local/notificationsagent:createrule',
                self::EFFECT_VIEW,
                self::RULE_CLONE,
                $type
            );
        }

        throw self::refusal('local/notificationsagent:editrule');
    }

    /**
     * Whether the current user may have an effect on this rule in a course.
     *
     * Read: the owner from any course they hold the door's capability in (assign.php offers their
     * rules for cloning); anybody else only for a rule of the course, as the rule lists show it to
     * them. Every other effect needs a rule of the course, and: manage and assign, the owner, manageallrule,
     * managecourserule over a rule (not a template) assigned to the course itself whose creator is a
     * non-student of it, or managesiterule on the site course; delete, the owner, manageallrule or
     * managesiterule; share, the owner or manageallrule; review a share, a rule its owner offered (the
     * door's capability is the right).
     *
     * A save rewrites the rule wherever it is assigned and makes the editor its owner, so to manage somebody else's
     * rule is asked in its other courses too ({@see self::may_manage_elsewhere()}). A rule a manager made required
     * is not its owner's to change, delete or share: that takes manageallrule, managesiterule on the site course or
     * forcerule, the right that made it required.
     *
     * @param context_course $context The course context the door acts in.
     * @param string $effect One of the EFFECT_* constants.
     * @return bool
     */
    private function allows(context_course $context, string $effect): bool {
        global $USER;

        $courseid = (int) $context->instanceid;
        $isowner = (int) $this->get_createdby() === (int) $USER->id;
        $manageall = has_capability('local/notificationsagent:manageallrule', $context);
        $managesite = $courseid === (int) SITEID && has_capability('local/notificationsagent:managesiterule', $context);
        $managecourse = has_capability('local/notificationsagent:managecourserule', $context);

        if ($effect === self::EFFECT_VIEW && $isowner) {
            return true;
        }
        if (!$this->in_course_scope($courseid)) {
            return false;
        }

        if (
            (int) $this->get_forced() === self::FORCED_RULE
            && in_array($effect, [self::EFFECT_MANAGE, self::EFFECT_DELETE, self::EFFECT_SHARE], true)
            && !$manageall && !$managesite
            && !has_capability('local/notificationsagent:forcerule', context_course::instance(SITEID))
        ) {
            return false;
        }

        switch ($effect) {
            case self::EFFECT_VIEW:
                return $manageall || $managesite
                    || (($managecourse || has_capability('local/notificationsagent:viewcourserule', $context))
                        && $this->listed_for_course_staff($courseid));
            case self::EFFECT_MANAGE:
            case self::EFFECT_ASSIGN:
                // The course's own rules as its list shows them ({@see self::get_rules_index()}): a rule assigned to a
                // category is not this course's to manage because its creator teaches another course of it.
                if ($isowner || $managesite) {
                    return true;
                }
                return ($manageall
                    || ($managecourse && !empty(self::get_course_rules($courseid, true, $this->get_id(), false, true))))
                    && ($effect === self::EFFECT_ASSIGN || $this->may_manage_elsewhere($courseid));
            case self::EFFECT_DELETE:
                return $isowner || $manageall || has_capability('local/notificationsagent:managesiterule', $context);
            case self::EFFECT_SHARE:
                return $isowner || $manageall;
            case self::EFFECT_REVIEW_SHARE:
                return (int) $this->get_shared() === self::SHARED_RULE;
        }

        return false;
    }

    /**
     * Whether the current user may manage the rule in every course and category it is assigned to besides this course.
     *
     * In a course, as somebody who runs its rules now ({@see self::owner_is_live_in_course()}); in a category, or on the
     * site course, only with manageallrule there: nobody else answers for every course the rule reaches.
     *
     * @param int $courseid The course already asked about.
     * @return bool
     */
    private function may_manage_elsewhere(int $courseid): bool {
        global $DB, $USER;

        foreach ($DB->get_records('notificationsagent_context', ['ruleid' => $this->get_id()]) as $assignment) {
            $iscourse = (int) $assignment->contextid === CONTEXT_COURSE;
            if ($iscourse && (int) $assignment->objectid === $courseid) {
                continue;
            }
            $context = $iscourse
                ? context_course::instance($assignment->objectid, IGNORE_MISSING)
                : \context_coursecat::instance($assignment->objectid, IGNORE_MISSING);
            if (!$context || has_capability('local/notificationsagent:manageallrule', $context)) {
                continue;
            }
            $manages = $iscourse && (int) $assignment->objectid !== (int) SITEID
                && has_capability('local/notificationsagent:managecourserule', $context)
                && self::owner_is_live_in_course(
                    (int) $USER->id,
                    $context,
                    static fn($above) => has_capability('local/notificationsagent:managecourserule', $above)
                );
            if (!$manages) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the rule belongs to a course: assigned to it or to a category above it, or, on the
     * site course, a site rule or a rule offered to the site.
     *
     * @param int $courseid The course id.
     * @return bool
     */
    private function in_course_scope(int $courseid): bool {
        if ($courseid === (int) SITEID) {
            return (int) $this->get_default_context() === (int) SITEID || (int) $this->get_shared() === self::SHARED_RULE;
        }

        return !empty(self::get_course_rules($courseid, false, $this->get_id()));
    }

    /**
     * Whether the course's rule lists show the rule to its staff ({@see self::get_rules_index()},
     * {@see self::get_rules_assign()}): a rule of a non-student, a forced rule or an assigned template.
     *
     * @param int $courseid The course id.
     * @return bool
     */
    private function listed_for_course_staff(int $courseid): bool {
        $id = $this->get_id();

        return !empty(self::get_course_rules($courseid, true, $id))
            || isset(self::get_course_rules_forced($courseid)[$id])
            || isset(self::get_assigned_templates($courseid)[$id]);
    }

    /**
     * Refuses a save whose posted conditions, exceptions or actions the user may not write.
     *
     * The form lists only the subplugins the user's capabilities allow and only this rule's
     * elements; a forged post or an imported file can name anything, so the save asks again,
     * before anything is written: an element updated or deleted is a row of this rule with the same
     * subplugin; one inserted or updated is of an enabled subplugin (a deletion may drop an element of a
     * disabled one); and each one written passes its subplugin's capability check and validation (the
     * scopes of its pickers, the activity the saving user sees) in the rule's course. An availability
     * tree is written only by a user {@see self::availability_allowed()} admits.
     *
     * @param stdClass $data Form data, courseid set by the server.
     * @throws \moodle_exception invalidruleelement
     */
    private function require_elements_allowed(stdClass $data): void {
        global $DB;

        $context = context_course::instance((int) $data->courseid);
        $maps = [
            editrule_form::FORM_JSON_CONDITION => notificationplugin::TYPE_CONDITION,
            editrule_form::FORM_JSON_EXCEPTION => notificationplugin::TYPE_CONDITION,
            editrule_form::FORM_JSON_ACTION => notificationplugin::TYPE_ACTION,
        ];
        $invalid = new \moodle_exception('invalidruleelement', 'local_notificationsagent');

        foreach ($maps as $field => $type) {
            $json = $data->{$field} ?? '';
            $entries = ($json === '' || $json === null) ? [] : json_decode((string) $json, true);
            if (!is_array($entries)) {
                throw $invalid;
            }
            $table = $type === notificationplugin::TYPE_ACTION ? 'notificationsagent_action' : 'notificationsagent_condition';
            $rows = $this->is_new() ? [] : $DB->get_records_menu($table, ['ruleid' => $this->get_id()], '', 'id, pluginname');
            $enabled = \core_plugin_manager::instance()->get_enabled_plugins('notifications' . $type) ?? [];

            foreach ($entries as $key => $entry) {
                // The availability tree is never one of these entries: ac's check_capability() is false for everybody,
                // which keeps it out of the form's lists and refuses it below.
                if (!is_array($entry) || !is_string($entry['pluginname'] ?? null)) {
                    throw $invalid;
                }
                $pluginname = $entry['pluginname'];
                $action = $entry['action'] ?? null;
                if (
                    $action === editrule_form::FORM_JSON_ACTION_UPDATE
                    || $action === editrule_form::FORM_JSON_ACTION_DELETE
                ) {
                    if (!is_int($key) || ($rows[$key] ?? null) !== $pluginname) {
                        throw $invalid;
                    }
                    if ($action === editrule_form::FORM_JSON_ACTION_DELETE) {
                        continue;
                    }
                } else if ($action !== editrule_form::FORM_JSON_ACTION_INSERT) {
                    throw $invalid;
                }
                if (!isset($enabled[$pluginname])) {
                    throw $invalid;
                }

                $plugin = notificationplugin::create_instance($key, $type, $pluginname, $this->to_record());
                if (!$plugin || !$plugin->check_capability($context)) {
                    throw $invalid;
                }
                $plugin->convert_parameters($data);
                if (!self::element_valid($plugin, (int) $data->courseid)) {
                    throw $invalid;
                }
            }
        }

        // An empty tree is how the form clears the condition, so only a tree with something in it asks the right
        // to write one; what it names must be items of the course, as the editor lists them.
        $availability = $data->{editrule_form::FORM_JSON_AC} ?? '';
        if ($availability !== '' && $availability !== null) {
            $plugin = is_string($availability)
                ? notificationplugin::create_instance(null, notificationplugin::TYPE_CONDITION, ac::NAME, $this->to_record())
                : null;
            if (!$plugin) {
                throw $invalid;
            }
            $plugin->convert_parameters($data);
            if (
                !custominfo::is_empty($plugin->get_parameters())
                && (!self::availability_allowed($context) || !self::element_valid($plugin, (int) $data->courseid))
            ) {
                throw $invalid;
            }
        }
    }

    /**
     * Decides a rule's stored elements with the checks a save of the rule form makes: after a course restore,
     * and when a paused rule is resumed ({@see self::require_resume_allowed()}).
     *
     * The backup file is not trusted: each condition, exception, availability and action row is an
     * element the restorer writes. It must be an enabled subplugin with a type and flag the form writes,
     * pass its subplugin's capability check for the user deciding (the restorer: core runs an asynchronous
     * restore or a course copy in the cron, as another user, so the restore names them), an availability
     * tree only for a user {@see self::availability_allowed()} admits, parameters no form writes refused
     * ({@see self::parameters_well_formed()}), and pass its validation in the course,
     * the scope of its picker and the user's view of the activity included, once the restore has mapped its
     * ids. A rule that fires more than once with no time between firings is left paused, as the form refuses it.
     *
     * @param int $courseid The course the rule was restored into.
     * @param int|null $userid The user deciding; null for the current user.
     * @return string self::RESTORE_REFUSED for an element the user may not write, self::RESTORE_UNRESOLVED
     *     for one naming an item the course does not have, else self::RESTORE_ACCEPTED.
     */
    public function restore_verdict(int $courseid, ?int $userid = null): string {
        global $DB;

        $context = context_course::instance($courseid);
        $tables = [
            notificationplugin::TYPE_CONDITION => 'notificationsagent_condition',
            notificationplugin::TYPE_ACTION => 'notificationsagent_action',
        ];
        $flags = [notificationplugin::COMPLEMENTARY_CONDITION, notificationplugin::COMPLEMENTARY_EXCEPTION];
        $verdict = self::RESTORE_ACCEPTED;
        foreach ($tables as $type => $table) {
            $enabled = \core_plugin_manager::instance()->get_enabled_plugins('notifications' . $type) ?? [];
            foreach ($DB->get_records($table, ['ruleid' => $this->get_id()]) as $row) {
                $isac = $type === notificationplugin::TYPE_CONDITION && $row->pluginname === ac::NAME;
                $plugin = $row->type === $type
                    ? notificationplugin::create_instance($row->id, $type, $row->pluginname, $this->to_record())
                    : null;
                if (
                    !$plugin
                    || ($type === notificationplugin::TYPE_CONDITION && !in_array((int) $row->complementary, $flags, true))
                    || (!$isac && (!isset($enabled[$row->pluginname]) || !$plugin->check_capability($context, $userid)))
                    || ($isac && trim((string) $plugin->get_parameters()) !== ''
                        && !self::availability_allowed($context, $userid))
                    || !self::parameters_well_formed($plugin)
                ) {
                    return self::RESTORE_REFUSED;
                }
                if (!self::element_valid($plugin, $courseid, $userid)) {
                    $verdict = self::RESTORE_UNRESOLVED;
                }
            }
        }
        if ((int) $this->get_timesfired() > self::MINIMUM_EXECUTION && (int) $this->get_runtime() < self::MINIMUM_RUNTIME) {
            $verdict = self::RESTORE_UNRESOLVED;
        }

        return $verdict;
    }

    /**
     * Refuses to resume a rule whose stored elements a save of the rule form would refuse now.
     *
     * A paused rule may be one a restore left paused because an item was not resolved, or have lost a
     * subplugin the administrator disabled or a subplugin capability of the user resuming it since it was
     * saved. Resuming decides its stored rows with {@see self::restore_verdict()} in its course, as the user
     * who resumes it; pausing asks nothing.
     *
     * @throws \moodle_exception invalidruleelement
     */
    public function require_resume_allowed(): void {
        $courseid = (int) $this->get_default_context();
        if ($courseid <= 0 || $this->restore_verdict($courseid) !== self::RESTORE_ACCEPTED) {
            throw new \moodle_exception('invalidruleelement', 'local_notificationsagent');
        }
    }

    /**
     * Whether every stored element of a rule has well-formed parameters ({@see self::parameters_well_formed()}).
     *
     * A restore asks it before anything loads the rule: loading a rule reads its elements' times into dates,
     * which a parameter no form writes breaks.
     *
     * @param int $ruleid The rule id.
     * @return bool
     */
    public static function stored_elements_well_formed(int $ruleid): bool {
        global $DB;

        $tables = [
            notificationplugin::TYPE_CONDITION => 'notificationsagent_condition',
            notificationplugin::TYPE_ACTION => 'notificationsagent_action',
        ];
        foreach ($tables as $type => $table) {
            foreach ($DB->get_records($table, ['ruleid' => $ruleid], '', 'id, pluginname') as $row) {
                $plugin = notificationplugin::create_instance($row->id, $type, $row->pluginname, $ruleid);
                if (!$plugin || !self::parameters_well_formed($plugin)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether an element's stored parameters that reach SQL and time arithmetic are whole numbers.
     *
     * The time, the activity, and the days, hours and minutes of a period: the form and the import write
     * numbers there, so anything else is a forged post or a hand-edited backup, refused before a subplugin
     * reads it. Parameters that are not a JSON object or list are refused too: every subplugin writes one. A condition whose
     * {@code cmid} column differs from the activity its parameters name is refused as well.
     *
     * @param notificationplugin $plugin The element, with the parameters to write.
     * @return bool
     */
    private static function parameters_well_formed(notificationplugin $plugin): bool {
        $stored = (string) ($plugin->get_parameters() ?? '');
        if ($stored === '') {
            return true;
        }
        $parameters = json_decode($stored, true);
        if (!is_array($parameters)) {
            return false;
        }
        $numeric = [
            notificationplugin::UI_TIME,
            notificationplugin::UI_ACTIVITY,
            notificationplugin::UI_DAYS,
            notificationplugin::UI_HOURS,
            notificationplugin::UI_MINUTES,
        ];
        foreach ($numeric as $key) {
            if (!array_key_exists($key, $parameters)) {
                continue;
            }
            $value = $parameters[$key];
            $integer = is_int($value)
                || (is_float($value) && is_finite($value) && floor($value) === $value)
                || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1);
            if (!$integer) {
                return false;
            }
        }

        // The observers of a deleted group or event find a condition by its column, and decide whether it is
        // broken from its parameters: the two name the same item in every save and every remap of a restore.
        if (
            $plugin instanceof notificationconditionplugin
            && $plugin->get_cmid() !== null
            && array_key_exists(notificationplugin::UI_ACTIVITY, $parameters)
            && (int) $plugin->get_cmid() !== (int) $parameters[notificationplugin::UI_ACTIVITY]
        ) {
            return false;
        }

        return true;
    }

    /**
     * Whether an element passes its subplugin's validation in a course, the scope of its picker included.
     *
     * The activity the validation checked must be one the user writing the element sees in the course, and any
     * other choice one the subplugin's picker offers that user ({@see notificationplugin::actor_may_choose()});
     * the cron and the observers validate without a user and skip both. (A save's parameters are numbers by
     * construction; stored ones are checked first by {@see self::restore_verdict()}.)
     *
     * @param notificationplugin $plugin The element, with the parameters to write.
     * @param int $courseid The rule's course.
     * @param int|null $userid The user writing the element; null for the current user.
     * @return bool
     */
    private static function element_valid(notificationplugin $plugin, int $courseid, ?int $userid = null): bool {
        global $USER;

        $errors = [];
        $result = $plugin->validation($courseid, $errors);
        if ($result === false || !empty($errors)) {
            return false;
        }

        $cmid = $plugin->get_validated_cmid();
        if ($cmid !== null && $courseid !== (int) SITEID) {
            $modinfo = get_fast_modinfo($courseid, $userid ?? 0);
            $cm = $modinfo->cms[$cmid] ?? null;
            if (!$cm || !$cm->uservisible) {
                return false;
            }
        }

        if ($courseid !== (int) SITEID && !$plugin->actor_may_choose($courseid, $userid ?? (int) $USER->id)) {
            return false;
        }

        return true;
    }
}
