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
 * @category   string
 * @copyright  2023 Proyecto UNIMOODLE
 * @author     UNIMOODLE Group (Coordinator) <direccion.area.estrategia.digital@uva.es>
 * @author     ISYC <soporte@isyc.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_notificationsagent\rule;

/**
 * Restore subplugin class
 */
class restore_local_notificationsagent_plugin extends restore_local_plugin {
    /** @var int[] Rules written paused, to resume once they pass the checks: active in the file, pauseafterrestore off */
    private array $toresume = [];

    /**
     * Define plugin structure
     *
     * @return restore_path_element[]
     */
    protected function define_course_plugin_structure() {
        return [
                new restore_path_element(
                    'local_notificationsagent_rule',
                    $this->get_pathfor('/rules/rule')
                ),
                new restore_path_element(
                    'local_notificationsagent_rule_context',
                    $this->get_pathfor('/rules/rule/contexts/context')
                ),
                new restore_path_element(
                    'local_notificationsagent_rule_condition',
                    $this->get_pathfor('/rules/rule/conditions/condition')
                ),
                new restore_path_element(
                    'local_notificationsagent_rule_action',
                    $this->get_pathfor('/rules/rule/actions/action')
                ),
                new restore_path_element(
                    'local_notificationsagent_rule_launched',
                    $this->get_pathfor('/rules/rule/launcheds/launched')
                ),
                new restore_path_element(
                    'local_notificationsagent_rule_report',
                    $this->get_pathfor('/rules/rule/reports/report')
                ),
        ];
    }

    /**
     * Procces plugin
     *
     * The backup file is untrusted input to every field of the rule form. A restorer who could not
     * create a rule in the course ({@see rule::require_create_allowed()}) restores none. The owner is
     * the restorer unless they hold manageallrule in the course and the original owner exists on this
     * site; the template, shared, default and forced flags come from the file only for a restorer
     * holding managesiterule, else the rule is a plain course rule. The firing count is held to the
     * form's bounds. The rule is written paused, and {@see self::after_restore_course()} resumes it once
     * its elements pass the checks a save makes.
     *
     * @param array $data
     *
     * @return void
     */
    public function process_local_notificationsagent_rule($data) {
        global $CFG, $DB;

        // Backups made with users keep the flag. Restoring without users drops student rules.
        // Older backups have no flag and are restored as they were.
        if (!empty($data['isstudentrule']) && empty($this->get_setting_value('users'))) {
            return;
        }

        $restorerid = (int) $this->task->get_userid();
        $coursecontext = \context_course::instance($this->task->get_courseid());
        if (
            !rule::use_allowed($coursecontext, $restorerid)
            || !has_capability('local/notificationsagent:createrule', $coursecontext, $restorerid)
        ) {
            $this->task->get_logger()->process(
                'A rule was not restored: the user restoring it may not create rules in this course',
                \backup::LOG_WARNING
            );
            return;
        }
        $originalid = $this->map_userid((int) $data['createdby']);
        $manageall = has_capability('local/notificationsagent:manageallrule', $coursecontext, $restorerid);
        if (!empty($data['isstudentrule']) && !($manageall && $originalid)) {
            // A student's rule is theirs; it is not given to the restorer, who would get a course rule out of it.
            return;
        }
        $managesite = has_capability(
            'local/notificationsagent:managesiterule',
            \context_course::instance(SITEID),
            $restorerid
        );
        $flag = static fn($value, int $set, int $unset): int => $managesite && (int) $value === $set ? $set : $unset;

        // Name and description get the cleaning the rule form gives the name.
        $nametype = empty($CFG->formatstringstriptags) ? PARAM_CLEANHTML : PARAM_TEXT;
        $record = new \stdClass();
        $record->name = clean_param($data['name'] ?? '', $nametype);
        $record->description = isset($data['description']) ? clean_param($data['description'], $nametype) : null;
        $record->status = rule::PAUSE_RULE;
        $record->createdby = $manageall && $originalid ? $originalid : $restorerid;
        $record->createdat = (int) $data['createdat'];
        $record->shared = $flag($data['shared'], rule::SHARED_RULE, rule::UNSHARED_RULE);
        $record->defaultrule = $flag($data['defaultrule'], 0, 1);
        $record->template = $flag($data['template'], rule::TEMPLATE_TYPE, rule::RULE_TYPE);
        $record->forced = $flag($data['forced'], rule::FORCED_RULE, rule::NONFORCED_RULE);
        $record->timesfired = min(rule::MAXIMUM_EXECUTION, max(rule::MINIMUM_EXECUTION, (int) $data['timesfired']));
        $record->runtime = max(0, (int) $data['runtime']);

        $newruleid = $DB->insert_record('notificationsagent_rule', $record);

        $this->set_mapping('notificationsagent_rule', $data['id'], $newruleid, false);
        if (!get_config('local_notificationsagent', 'pauseafterrestore') && (int) $data['status'] === rule::RESUME_RULE) {
            $this->toresume[] = (int) $newruleid;
        }
    }

    /**
     * Procces plugin context
     *
     * Only the assignment to the course being restored is kept; any other assignment the file names is
     * dropped. On the site course, a restorer holding managesiterule keeps the file's assignments.
     *
     * @param array $data
     *
     * @return void
     */
    public function process_local_notificationsagent_rule_context($data) {
        global $DB;

        $ruleid = $this->get_restored_ruleid($data['ruleid']);
        if (empty($ruleid)) {
            return;
        }

        $courseid = (int) $this->task->get_courseid();
        $record = new \stdClass();
        $record->ruleid = $ruleid;
        $managesite = has_capability(
            'local/notificationsagent:managesiterule',
            \context_course::instance(SITEID),
            (int) $this->task->get_userid()
        );
        if ($courseid == SITEID && $managesite) {
            $record->contextid = $data['contextid'];
            $record->objectid = $data['objectid'];
        } else {
            $mapped = (int) $this->get_mappingid('course', $data['objectid']);
            if ((int) $data['contextid'] !== CONTEXT_COURSE || $mapped !== $courseid) {
                return;
            }
            $record->contextid = CONTEXT_COURSE;
            $record->objectid = $courseid;
        }
        if ($DB->record_exists('notificationsagent_context', (array) $record)) {
            return;
        }

        $DB->insert_record('notificationsagent_context', $record);
    }

    /**
     * Procces plugin condition
     *
     * @param array $data
     *
     * @return void
     */
    public function process_local_notificationsagent_rule_condition($data) {
        global $DB;

        $ruleid = $this->get_restored_ruleid($data['ruleid']);
        if (empty($ruleid)) {
            return;
        }

        $record = new \stdClass();
        $record->ruleid = $ruleid;
        $record->pluginname = $data['pluginname'];
        $record->type = $data['type'];
        $record->parameters = $data['parameters'];
        $record->cmid = $data['cmid'];
        $record->complementary = $data['complementary'];

        $newconditionid = $DB->insert_record('notificationsagent_condition', $record);
        \local_notificationsagent\notificationsagent::invalidate_conditions_cache();

        $this->set_mapping('notificationsagent_condition', $data['id'], $newconditionid, false);
    }

    /**
     * Procces plugin action
     *
     * @param array $data
     *
     * @return void
     */
    public function process_local_notificationsagent_rule_action($data) {
        global $DB;

        $ruleid = $this->get_restored_ruleid($data['ruleid']);
        if (empty($ruleid)) {
            return;
        }

        $record = new \stdClass();
        $record->ruleid = $ruleid;
        $record->pluginname = $data['pluginname'];
        $record->type = $data['type'];
        $record->parameters = $data['parameters'];

        $newactionid = $DB->insert_record('notificationsagent_action', $record);

        $this->set_mapping('notificationsagent_action', $data['id'], $newactionid, false);
    }

    /**
     * Procces plugin launched
     *
     * @param array $data
     *
     * @return void
     */
    public function process_local_notificationsagent_rule_launched($data) {
        global $DB;

        // Only import the history of rules launched if the source and target course is the same.
        if ($this->task->get_old_courseid() == $this->task->get_courseid()) {
            $ruleid = $this->get_restored_ruleid($data['ruleid']);
            // The count of a rule that fires for the whole course is nobody's: -1, and 0 in older backups.
            $userid = (int) $data['userid'] > 0
                ? $this->get_restored_userid((int) $data['userid'])
                : (empty($this->get_setting_value('users')) ? 0 : \local_notificationsagent\notificationsagent::GENERIC_USERID);
            if (empty($ruleid) || empty($userid)) {
                return;
            }

            $record = new \stdClass();
            $record->ruleid = $ruleid;
            $record->courseid = $this->get_mappingid('course', $data['courseid']);
            $record->userid = $userid;
            if (
                $DB->record_exists(
                    'notificationsagent_launched',
                    ['ruleid' => $ruleid, 'courseid' => $record->courseid, 'userid' => $userid]
                )
            ) {
                return;
            }
            $record->timesfired = min(rule::MAXIMUM_EXECUTION, max(0, (int) $data['timesfired']));
            $record->timecreated = (int) $data['timecreated'];
            $record->timemodified = (int) $data['timemodified'];

            $DB->insert_record('notificationsagent_launched', $record);
        }
    }

    /**
     * Procces plugin report
     *
     * @param array $data
     *
     * @return void
     */
    public function process_local_notificationsagent_rule_report($data) {
        global $DB;

        // Only import the history of report records if the source and target course is the same.
        if ($this->task->get_old_courseid() == $this->task->get_courseid()) {
            $ruleid = $this->get_restored_ruleid($data['ruleid']);
            $userid = $this->get_restored_userid((int) $data['userid']);
            if (empty($ruleid) || empty($userid)) {
                return;
            }

            $record = new \stdClass();
            $record->ruleid = $ruleid;
            $record->userid = $userid;
            $record->courseid = $this->get_mappingid('course', $data['courseid']);
            $record->actionid = $this->get_mappingid('notificationsagent_action', $data['actionid']);
            $record->actiondetail = $data['actiondetail'];
            $record->timestamp = $data['timestamp'];

            $DB->insert_record('notificationsagent_report', $record);
        }
    }

    /**
     * Update the necessary ids and json parameters for each subplugin of the restored rules.
     *
     * @param int[] $ruleids Rules this restore wrote
     * @return void
     */
    protected function update_subplugins(array $ruleids) {
        foreach ($ruleids as $ruleid) {
            $instance = new rule($ruleid);
            $subplugins = array_merge(
                $instance->get_conditions_to_evaluate(),
                $instance->get_exceptions(),
                $instance->get_actions()
            );

            foreach ($subplugins as $subplugin) {
                $subplugin->update_after_restore(
                    $this->task->get_restoreid(),
                    $this->task->get_courseid(),
                    $this->task->get_logger()
                );
            }
        }
    }

    /**
     * Decide each restored rule as a save of the rule form decides it.
     *
     * A rule with an element the restorer may not write, or with no assignment, is not restored. A rule naming an
     * item the restore did not bring (a group, a forum, a user) points at nothing or at the source course: it stays
     * paused for its owner to fix, as the observers pause a rule whose activity was deleted. The others are resumed
     * when the file and the site's setting want them resumed.
     *
     * The restorer decides, not whoever runs the task: an asynchronous restore and a course copy run in the cron,
     * so the session is switched to the restorer while the elements are decided (the condition subplugins ask
     * their capability of the session's user).
     *
     * @param int[] $ruleids Rules this restore wrote
     * @return void
     */
    protected function decide_restored_rules(array $ruleids): void {
        global $USER;

        $restorerid = (int) $this->task->get_userid();
        $previous = $USER;
        $switch = (int) $USER->id !== $restorerid;
        if ($switch) {
            $restorer = \core_user::get_user($restorerid);
            if (!$restorer || !empty($restorer->deleted)) {
                // Nobody to decide as: the rules stay paused, as an unresolved rule does.
                return;
            }
            \core\session\manager::set_user($restorer);
        }
        try {
            $this->decide_restored_rules_as($ruleids, $restorerid);
        } finally {
            if ($switch) {
                \core\session\manager::set_user($previous);
            }
        }
    }

    /**
     * Decide each restored rule as the restorer ({@see self::decide_restored_rules()}).
     *
     * @param int[] $ruleids Rules this restore wrote
     * @param int $restorerid The user restoring them
     * @return void
     */
    private function decide_restored_rules_as(array $ruleids, int $restorerid): void {
        global $DB;

        $courseid = (int) $this->task->get_courseid();
        foreach ($ruleids as $ruleid) {
            $verdict = (new rule($ruleid))->restore_verdict($courseid, $restorerid);
            $unassigned = !$DB->record_exists('notificationsagent_context', ['ruleid' => $ruleid]);
            if ($verdict === rule::RESTORE_REFUSED || $unassigned) {
                \local_notificationsagent\local\rule_eraser::erase_rules([$ruleid]);
                $this->task->get_logger()->process(
                    'Rule ' . $ruleid . ($unassigned
                        ? ' is assigned to no course this restore may write; it was not restored'
                        : ' has an element the user restoring it may not add; it was not restored'),
                    \backup::LOG_WARNING
                );
                continue;
            }
            if ($verdict === rule::RESTORE_UNRESOLVED) {
                $this->task->get_logger()->process(
                    'Rule ' . $ruleid . ' refers to items that were not restored, or fires again with no time between'
                        . ' firings; it was paused',
                    \backup::LOG_WARNING
                );
                continue;
            }
            if (in_array($ruleid, $this->toresume, true)) {
                $DB->set_field('notificationsagent_rule', 'status', rule::RESUME_RULE, ['id' => $ruleid]);
                \local_notificationsagent\task\schedule_rules_task::queue((int) $ruleid, [$courseid]);
            }
        }
    }

    /**
     * Detach from the course the rules the restore replaces, when TARGET_CURRENT_DELETING or TARGET_EXISTING_DELETING is marked.
     *
     * Deleting a course's contents removes the course's assignment, not the rule: a site template or a rule assigned
     * to another course or a category keeps its other assignments, and only a rule left with none is erased
     * ({@see \local_notificationsagent\local\rule_eraser::detach_context()}).
     *
     * @param int[] $restored Rules this restore wrote, which stay
     * @return void
     */
    protected function delete_rules(array $restored) {
        $courseid = (int) $this->task->get_courseid();
        $replaced = array_diff(
            \local_notificationsagent\local\rule_eraser::rules_in_context(CONTEXT_COURSE, $courseid),
            $restored
        );
        if ($replaced) {
            \local_notificationsagent\local\rule_eraser::detach_context(CONTEXT_COURSE, $courseid, null, array_values($replaced));
        }
    }

    /**
     * Executed after course restore is complete.
     *
     * This method is only executed if course configuration was overridden.
     *
     * @return void
     */
    public function after_restore_course() {
        $restored = $this->drop_malformed_rules($this->get_restored_ruleids());
        $this->update_subplugins($restored);
        $this->decide_restored_rules($restored);

        if (
            $this->task->get_target() == backup::TARGET_CURRENT_DELETING
            || $this->task->get_target() == backup::TARGET_EXISTING_DELETING
        ) {
            $this->delete_rules($restored);
        }

        \local_notificationsagent\notificationsagent::invalidate_conditions_cache();
    }

    /**
     * Erase the restored rules with an element whose parameters no form writes, before anything loads them.
     *
     * @param int[] $ruleids Rules this restore wrote
     * @return int[] The rules kept
     */
    private function drop_malformed_rules(array $ruleids): array {
        $kept = [];
        foreach ($ruleids as $ruleid) {
            if (rule::stored_elements_well_formed($ruleid)) {
                $kept[] = $ruleid;
                continue;
            }
            \local_notificationsagent\local\rule_eraser::erase_rules([$ruleid]);
            $this->task->get_logger()->process(
                'Rule ' . $ruleid . ' has an element with parameters the rule form never writes; it was not restored',
                \backup::LOG_WARNING
            );
        }

        return $kept;
    }

    /**
     * Ids of the rules this restore wrote.
     *
     * @return int[]
     */
    private function get_restored_ruleids(): array {
        global $DB;

        $ids = $DB->get_fieldset_select(
            'backup_ids_temp',
            'newitemid',
            'backupid = :backupid AND itemname = :itemname AND newitemid > 0',
            ['backupid' => $this->task->get_restoreid(), 'itemname' => 'notificationsagent_rule']
        );

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * New rule id, or 0 when that rule was not restored.
     *
     * @param int $oldruleid Rule id in the backup
     * @return int
     */
    private function get_restored_ruleid($oldruleid): int {
        return (int) $this->get_mappingid('notificationsagent_rule', $oldruleid);
    }

    /**
     * The original owner on this site: the restore's mapping of the user, or on the same site the same
     * user while their account exists; 0 when neither.
     *
     * @param int $olduserid User id in the backup
     * @return int
     */
    private function map_userid(int $olduserid): int {
        global $DB;

        $mapped = (int) $this->get_mappingid('user', $olduserid);
        if ($mapped) {
            return $mapped;
        }
        if ($this->task->is_samesite() && $DB->record_exists('user', ['id' => $olduserid, 'deleted' => 0])) {
            return $olduserid;
        }

        return 0;
    }

    /**
     * The user a history row belongs to on this site, or 0 when the restore brought no such user.
     *
     * History is restored only with the users: a row whose person the restore did not map is skipped,
     * never given to the old id or to the user running the restore.
     *
     * @param int $olduserid User id in the backup
     * @return int
     */
    private function get_restored_userid(int $olduserid): int {
        if (empty($this->get_setting_value('users'))) {
            return 0;
        }

        return (int) $this->get_mappingid('user', $olduserid);
    }
}
