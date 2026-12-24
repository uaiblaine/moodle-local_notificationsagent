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

use local_notificationsagent\helper\helper;
use local_notificationsagent\local\rule_eraser;
use stdClass;

/**
 * Notifications agent main class
 */
class notificationsagent {
    /** @var int All users are affected by the action/condition */
    public const GENERIC_USERID = -1;
    /** @var string Condition Availability type */
    private const CONDITION_AVAILABILITY = 'ac';
    /** @var int Default CMID for news type forum */
    public const FORUM_NEWS_CMID = -1;
    /** @var int Default USERID for grading course item */
    public const USERID_COURSEITEM = -1;
    /** @var int Seconds after which a rebuild still marked as in progress is taken for dead */
    private const REBUILD_LIMIT = HOURSECS;
    /** @var int Users named in one statement */
    private const CHUNK = 1000;

    /** @var array Cache of is_course_visible_for_rules() results keyed by course id. */
    private static $coursevisibleforrulescache = [];

    /** @var int[]|null Role ids with the student archetype. Null until the first lookup. */
    private static $studentroleids = null;

    /**
     * Current Unix timestamp via the Moodle Clock API (testable; replaces time() in plugin code).
     *
     * @return int
     */
    public static function now(): int {
        return self::get_clock()->time();
    }

    /**
     * Resolve the Clock service from the DI container.
     *
     * @return \core\clock
     */
    public static function get_clock(): \core\clock {
        return \core\di::get(\core\clock::class);
    }

    /**
     * Whether rules may run for a course (visible course in a visible category chain).
     *
     * @param int $courseid
     * @return bool
     */
    public static function is_course_visible_for_rules($courseid) {
        global $DB;

        if ($courseid <= 0 || $courseid == SITEID) {
            return false;
        }
        if (array_key_exists($courseid, self::$coursevisibleforrulescache)) {
            return self::$coursevisibleforrulescache[$courseid];
        }
        $course = $DB->get_record('course', ['id' => $courseid], 'id, visible, category', IGNORE_MISSING);
        if (!$course || empty($course->visible)) {
            self::$coursevisibleforrulescache[$courseid] = false;
            return false;
        }
        $categoryid = $course->category;
        while ($categoryid) {
            $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id, visible, parent', IGNORE_MISSING);
            if (!$category || empty($category->visible)) {
                self::$coursevisibleforrulescache[$courseid] = false;
                return false;
            }
            $categoryid = $category->parent;
        }
        self::$coursevisibleforrulescache[$courseid] = true;
        return true;
    }

    /**
     * Forget the visibility of the courses this process has asked about.
     *
     * One cron process runs many tasks, and a course may be shown between two of them.
     *
     * @return void
     */
    public static function reset_course_visibility_cache(): void {
        self::$coursevisibleforrulescache = [];
    }

    /**
     * Get the current conditions by plugin and course id
     *
     * @param string $pluginname Plugin name
     * @param int $courseid Course id
     *
     * @return array $data Plugin and course conditions
     */
    public static function get_conditions_by_course($pluginname, $courseid) {
        if (!self::is_course_visible_for_rules($courseid)) {
            return [];
        }

        $conditionssql = 'SELECT nc.id, nr.id AS ruleid, nc.parameters, nc.pluginname, nctx.contextid, nctx.objectid
                            FROM {notificationsagent_condition} nc
                            JOIN {notificationsagent_rule} nr ON nc.ruleid = nr.id
                             AND nr.status = 0 AND nr.template = 1 AND nr.deleted = 0
                            JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
                             AND ((nctx.contextid = :categorycontextid)
                              OR (nctx.contextid = :coursecontextid AND nctx.objectid = :courseid))
                           WHERE nc.pluginname = :pluginname
        ';
        $conditions = self::get_cached_conditions(
            'course_' . $pluginname . '_' . $courseid,
            $conditionssql,
            [
                'pluginname' => $pluginname,
                'categorycontextid' => CONTEXT_COURSECAT,
                'coursecontextid' => CONTEXT_COURSE,
                'courseid' => $courseid,
            ]
        );

        return self::filter_conditions_by_context($conditions, $courseid);
    }

    /**
     * Purge the cached condition queries.
     *
     * Must be called wherever rules, conditions or rule contexts are modified.
     *
     * @return void
     */
    public static function invalidate_conditions_cache() {
        \cache::make('local_notificationsagent', 'conditions')->purge();
    }

    /**
     * Run a condition query through the application cache.
     *
     * Only the raw query result is cached. Course visibility and category membership
     * are resolved by the callers so that course changes take effect without a purge.
     *
     * @param string $cachekey Cache key for this query
     * @param string $sql Query to run on a cache miss
     * @param array $params Query parameters
     *
     * @return array Condition records
     */
    private static function get_cached_conditions($cachekey, $sql, $params) {
        global $DB;

        $cache = \cache::make('local_notificationsagent', 'conditions');

        if (($cached = $cache->get($cachekey)) !== false) {
            return $cached;
        }

        $data = [];
        $conditions = $DB->get_recordset_sql($sql, $params);
        foreach ($conditions as $condition) {
            $data[] = $condition;
        }
        $conditions->close();

        $cache->set($cachekey, $data);

        return $data;
    }

    /**
     * Keep the conditions whose context applies to the given course.
     *
     * @param array $conditions Condition records
     * @param int $courseid Course id
     *
     * @return array $data Conditions indexed by condition id
     */
    private static function filter_conditions_by_context($conditions, $courseid) {
        $categoryids = null;
        $data = [];

        foreach ($conditions as $condition) {
            $conditionid = $condition->id;

            if (isset($data[$conditionid])) {
                continue;
            }

            $contextid = $condition->contextid;
            $objectid = $condition->objectid;
            if ($contextid == CONTEXT_COURSE) {
                $data[$conditionid] = $condition;
                continue;
            }

            // If is category, the course must be inside it.
            $categoryids ??= self::get_category_ids_of_course((int) $courseid);
            if (in_array((int) $objectid, $categoryids, true)) {
                $data[$conditionid] = $condition;
            }
        }

        return $data;
    }

    /**
     * The course's category and every category above it.
     *
     * Read from the tree and never through core_course_category::get(), which answers for whoever is logged in: the
     * observers run in a student's request, and a hidden category throws there.
     *
     * @param int $courseid Course id
     * @return int[]
     */
    public static function get_category_ids_of_course(int $courseid): array {
        global $DB;

        $path = $DB->get_field_sql(
            'SELECT cc.path FROM {course} c JOIN {course_categories} cc ON cc.id = c.category WHERE c.id = ?',
            [$courseid]
        );

        return $path ? array_map('intval', explode('/', trim($path, '/'))) : [];
    }

    /**
     * Every course inside a category, at any depth, whoever asks.
     *
     * @param int $categoryid Category id
     * @return int[]
     */
    public static function get_course_ids_in_category(int $categoryid): array {
        global $DB;

        $path = $DB->get_field('course_categories', 'path', ['id' => $categoryid]);
        if (!$path) {
            return [];
        }

        return array_map('intval', $DB->get_fieldset_sql(
            'SELECT c.id
               FROM {course} c
               JOIN {course_categories} cc ON cc.id = c.category
              WHERE cc.id = :categoryid OR ' . $DB->sql_like('cc.path', ':below') . '
           ORDER BY c.id',
            ['categoryid' => $categoryid, 'below' => $DB->sql_like_escape($path) . '/%']
        ));
    }

    /**
     * Get the current conditions by plugin, course and cmid
     *
     * @param string $pluginname Plugin name
     * @param int $courseid Course id
     * @param int $cmid Course module id
     *
     * @return array $data Plugin, course and cmid conditions
     */
    public static function get_conditions_by_cm($pluginname, $courseid, $cmid) {
        if (!self::is_course_visible_for_rules($courseid)) {
            return [];
        }

        $conditionssql = 'SELECT nc.id, nr.id AS ruleid, nc.parameters, nc.pluginname, nctx.contextid, nctx.objectid
                            FROM {notificationsagent_condition} nc
                            JOIN {notificationsagent_rule} nr ON nc.ruleid = nr.id
                             AND nr.status = 0 AND nr.template = 1 AND nr.deleted = 0
                            JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
                             AND ((nctx.contextid = :categorycontextid)
                              OR (nctx.contextid = :coursecontextid AND nctx.objectid = :courseid))
                           WHERE nc.pluginname = :pluginname
                             AND nc.cmid = :cmid
        ';
        $conditions = self::get_cached_conditions(
            'cm_' . $pluginname . '_' . $courseid . '_' . $cmid,
            $conditionssql,
            [
                'pluginname' => $pluginname,
                'categorycontextid' => CONTEXT_COURSECAT,
                'coursecontextid' => CONTEXT_COURSE,
                'courseid' => $courseid,
                'cmid' => $cmid,
            ]
        );

        return self::filter_conditions_by_context($conditions, $courseid);
    }

    /**
     * Get the current plugin conditions
     *
     * @param string $pluginname Plugin name
     *
     * @return array $data Plugin conditions
     */
    public static function get_conditions_by_plugin($pluginname) {
        global $DB;

        $data = [];

        $conditionssql = 'SELECT nc.id, nr.id AS ruleid, nc.parameters
                            FROM {notificationsagent_rule} nr
                            JOIN {notificationsagent_condition} nc ON nr.id = nc.ruleid
                             AND nr.status = 0 AND nr.template = 1  AND nr.deleted = 0
                           WHERE nc.pluginname = :pluginname
        ';
        $conditions = $DB->get_recordset_sql(
            $conditionssql,
            [
                'pluginname' => $pluginname,
            ]
        );

        $coursesbyrule = [];

        if ($conditions->valid()) {
            foreach ($conditions as $condition) {
                $conditionid = $condition->id;
                $ruleid = $condition->ruleid;
                if (!isset($coursesbyrule[$ruleid])) {
                    $coursesbyrule[$ruleid] = self::get_all_courses_by_ruleid($ruleid);
                }
                $condition->courses = $coursesbyrule[$ruleid];
                $data[$conditionid] = $condition;
            }
        }

        $conditions->close();

        return $data;
    }

    /**
     * Get conditions of type availability condition
     *
     * @return array $data Availability conditions
     */
    public static function get_availability_conditions() {
        global $DB;

        $data = [];

        $conditionssql = 'SELECT nc.id, nr.id AS ruleid, nc.parameters
                                     FROM {notificationsagent_rule} nr
                                     JOIN {notificationsagent_condition} nc ON nr.id = nc.ruleid
                                      AND nr.status = 0 AND nr.template = 1  AND nr.deleted = 0
                                    WHERE nc.pluginname = :pluginname
                                    AND NOT EXISTS (
                                        SELECT ncaux.id, nraux.id AS ruleid
                                        FROM {notificationsagent_rule} nraux
                                        JOIN {notificationsagent_condition} ncaux ON nraux.id = ncaux.ruleid
                                        WHERE nraux.id = nr.id AND ncaux.pluginname != :pluginnameaux
                                    )
        ';
        $conditions = $DB->get_recordset_sql(
            $conditionssql,
            [
                'pluginname' => self::CONDITION_AVAILABILITY,
                'pluginnameaux' => self::CONDITION_AVAILABILITY,
            ]
        );

        $coursesbyrule = [];

        if ($conditions->valid()) {
            foreach ($conditions as $condition) {
                $conditionid = $condition->id;
                $ruleid = $condition->ruleid;
                if (!isset($coursesbyrule[$ruleid])) {
                    $coursesbyrule[$ruleid] = self::get_all_courses_by_ruleid($ruleid);
                }
                $condition->courses = $coursesbyrule[$ruleid];
                $data[$conditionid] = $condition;
            }
        }

        $conditions->close();

        return $data;
    }

    /**
     * Get the courses associated with the category context given a ruleid
     *
     * @param int $id Rule id
     *
     * @return array $data Courses where the rule is applied
     */
    public static function get_course_category_context_byruleid($id) {
        global $DB;

        $data = [];

        $sqlcategoryctx = 'SELECT nctx.objectid AS id
                             FROM {notificationsagent_rule} nr
                             JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                              AND nctx.contextid = :categorycontextid
                            WHERE nr.id = :ruleid
        ';
        $categories = $DB->get_records_sql($sqlcategoryctx, [
            'ruleid' => $id,
            'categorycontextid' => CONTEXT_COURSECAT,
        ]);

        if (!empty($categories)) {
            foreach ($categories as $category) {
                $data = array_merge($data, self::get_course_ids_in_category((int) $category->id));
            }
        }

        return $data;
    }

    /**
     * Get the courses associated with the category context given a ruleid
     *
     * @param int $id Rule id
     *
     * @return array $data Courses where the rule is applied
     */
    public static function get_all_courses_by_ruleid($id) {
        global $DB;

        $data = [];

        $sqlcategoryctx = 'SELECT nctx.id, nctx.objectid, nctx.contextid
                             FROM {notificationsagent_rule} nr
                             JOIN {notificationsagent_context} nctx ON nr.id = nctx.ruleid
                          AND NOT (nctx.contextid = :coursecontextid AND nctx.objectid = :siteid)
                            WHERE nr.id = :ruleid
                              AND nr.status = 0 AND nr.template = 1  AND nr.deleted = 0
        ';
        $contexts = $DB->get_records_sql($sqlcategoryctx, [
            'coursecontextid' => CONTEXT_COURSE,
            'siteid' => SITEID,
            'ruleid' => $id,
        ]);

        if (!empty($contexts)) {
            foreach ($contexts as $context) {
                $contextid = $context->contextid;
                $objectid = $context->objectid;
                if ($contextid == CONTEXT_COURSE) {
                    if (self::is_course_visible_for_rules($objectid)) {
                        $data[$objectid] = $objectid;
                    }
                    continue;
                }

                if ($contextid == CONTEXT_COURSECAT) {
                    $catvisible = $DB->get_field('course_categories', 'visible', ['id' => $objectid], IGNORE_MISSING);
                    if (empty($catvisible)) {
                        continue;
                    }
                    foreach (self::get_course_ids_in_category((int) $objectid) as $courseid) {
                        if (self::is_course_visible_for_rules($courseid)) {
                            $data[$courseid] = $courseid;
                        }
                    }
                }
            }
        }

        return $data;
    }

    /**
     * Role ids whose archetype is student.
     *
     * The default student role is not always id 5. A site can remove it and
     * create another role with the same archetype. Several roles may share it.
     *
     * @return int[]
     */
    public static function get_student_role_ids(): array {
        if (self::$studentroleids === null) {
            $roles = get_archetype_roles('student');
            self::$studentroleids = array_map('intval', array_keys($roles));
        }

        return self::$studentroleids;
    }

    /**
     * Whether a role id belongs to the student archetype.
     *
     * @param int $roleid Role identifier
     * @return bool
     */
    public static function is_student_role(int $roleid): bool {
        return in_array($roleid, self::get_student_role_ids(), true);
    }

    /**
     * Clear the cached student-archetype role ids.
     *
     * @return void
     */
    public static function reset_student_role_ids_cache(): void {
        self::$studentroleids = null;
    }

    /**
     * Students enrolled in a course context.
     *
     * One call per student-archetype role. Passing every id to get_role_users()
     * at once emits a debugging when the field list does not start with ra.id.
     * A user who holds two of those roles is returned once.
     *
     * @param \context $context Course context
     * @return array Users keyed by id
     */
    public static function get_usersbycourse($context): array {
        // One call per role: core wants a role assignment id as the key when several roles are asked at once.
        $holders = [];
        foreach (self::get_student_role_ids() as $roleid) {
            $holders += get_role_users(
                $roleid,
                $context,
                false,
                'u.*',
                '',
                true,
                '',
                '',
                '',
                'u.suspended = 0',
                ''
            );
        }
        if (empty($holders)) {
            return [];
        }

        // A role assignment outlives an enrolment that was suspended or has ended: only users who are
        // participants now are recipients.
        $active = get_enrolled_users($context, '', 0, 'u.id', null, 0, 0, true);

        return array_intersect_key($holders, $active);
    }

    /**
     * Whether a user is one of the students {@see self::get_usersbycourse()} returns, without loading the others.
     *
     * @param int $userid User id
     * @param \context_course $context Course context
     * @return bool
     */
    public static function is_course_student(int $userid, \context_course $context): bool {
        global $DB;

        $roleids = self::get_student_role_ids();
        if ($userid <= 0 || !$roleids) {
            return false;
        }
        [$rolesql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'role');

        return $DB->record_exists_sql(
            "SELECT 1
               FROM {role_assignments} ra
               JOIN {user} u ON u.id = ra.userid AND u.deleted = 0 AND u.suspended = 0
              WHERE ra.contextid = :contextid AND ra.userid = :userid AND ra.roleid {$rolesql}",
            ['contextid' => $context->id, 'userid' => $userid] + $params
        ) && is_enrolled($context, $userid, '', true);
    }

    /**
     * Whether a user holds a role of the student archetype in the course, enrolled or not.
     *
     * @param int $userid User id
     * @param \context_course $context Course context
     * @return bool
     */
    public static function has_student_role(int $userid, \context_course $context): bool {
        global $DB;

        $roleids = self::get_student_role_ids();
        if ($userid <= 0 || !$roleids) {
            return false;
        }
        [$rolesql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'role');

        return $DB->record_exists_select(
            'role_assignments',
            "contextid = :contextid AND userid = :userid AND roleid {$rolesql}",
            ['contextid' => $context->id, 'userid' => $userid] + $params
        );
    }

    /**
     * Return the MUC store for rule trigger rebuild state.
     *
     * @return \cache
     */
    private static function get_rebuild_state_cache(): \cache {
        return \cache::make('local_notificationsagent', 'rebuildstate');
    }

    /**
     * Build the MUC key for a rule/course rebuild state entry.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return string
     */
    private static function get_rebuild_state_key(int $ruleid, int $courseid): string {
        return $ruleid . '_' . $courseid;
    }

    /**
     * Increment and return the rebuild token for a rule and course.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return int New token value
     */
    public static function bump_rebuild_token(int $ruleid, int $courseid): int {
        $token = self::get_rebuild_token($ruleid, $courseid) + 1;
        self::get_rebuild_state_cache()->set(self::get_rebuild_state_key($ruleid, $courseid), $token);

        return $token;
    }

    /**
     * Return the current rebuild token for a rule and course.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return int 0 when none is stored
     */
    public static function get_rebuild_token(int $ruleid, int $courseid): int {
        return (int) self::get_rebuild_state_cache()->get(self::get_rebuild_state_key($ruleid, $courseid));
    }

    /**
     * Whether a later save asked for another rebuild of a rule in a course.
     *
     * Only a higher token says so. A cache may lose its entries at any moment, and a rebuild skipped for that would
     * leave the rule with no trigger, since the save has deleted them; one done twice changes nothing.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @param int $token Token of the rebuild
     * @return bool
     */
    public static function is_rebuild_superseded(int $ruleid, int $courseid, int $token): bool {
        return self::get_rebuild_token($ruleid, $courseid) > $token;
    }

    /**
     * Set whether a trigger rebuild is in progress for a rule and course.
     *
     * Kept apart from the token, which a save may raise meanwhile, and with its time: a process that is killed never
     * takes the mark away.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @param bool $inprogress Rebuild in progress flag
     */
    public static function set_rebuild_in_progress(int $ruleid, int $courseid, bool $inprogress): void {
        $key = self::get_rebuild_state_key($ruleid, $courseid) . '_busy';
        if ($inprogress) {
            self::get_rebuild_state_cache()->set($key, self::now());
        } else {
            self::get_rebuild_state_cache()->delete($key);
        }
    }

    /**
     * Whether a trigger rebuild is in progress for a rule and course.
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @return bool
     */
    public static function is_rebuild_in_progress(int $ruleid, int $courseid): bool {
        $since = self::get_rebuild_state_cache()->get(self::get_rebuild_state_key($ruleid, $courseid) . '_busy');

        return $since !== false && (int) $since > self::now() - self::REBUILD_LIMIT;
    }

    /**
     *
     * Set timer cache in the notifications agent cache table.
     *
     * @param array $deletedata
     * @param array $insertdata
     * @param array $params Placeholder values of the $deletedata fragments
     *
     * @return void
     */
    public static function set_timer_cache($deletedata, $insertdata, $params = []) {
        global $DB;
        if (!empty($deletedata)) {
            $todelete = implode(' OR ', $deletedata);
            $DB->delete_records_select('notificationsagent_cache', $todelete, $params);
        }
        if (!empty($insertdata)) {
            $DB->insert_records('notificationsagent_cache', $insertdata);
        }
    }

    /**
     * Set a time trigger for a specific rule, condition, user, and course.
     *
     * @param array $deletedata
     * @param array $insertdata
     * @param array $params Placeholder values of the $deletedata fragments
     *
     * @return void
     */
    public static function set_time_trigger($deletedata, $insertdata, $params = []) {
        global $DB;

        if (!empty($deletedata)) {
            $todelete = implode(' OR ', $deletedata);
            $DB->delete_records_select('notificationsagent_triggers', $todelete, $params);
        }
        if (!empty($insertdata)) {
            $DB->insert_records('notificationsagent_triggers', $insertdata);
        }
    }

    /**
     * Schedule a student who joined a course after a generic rule's notification went out there.
     *
     * A generic rule fires for {@see self::GENERIC_USERID} and reaches whoever {@see self::get_usersbycourse()} returns
     * at that moment; a notification still due reaches a newcomer with everybody. A role assignment also comes from a
     * second student role, a re-enrolment or a second enrolment method of somebody a notification already reached, so
     * the decision reads what this student was sent ({@see rule::get_times_sent()}): they are scheduled while they have
     * fewer sends than the generic notifications that already went out. Every condition observing the assignment
     * calls this, and the rule keeps one trigger per student, due when its latest condition is. A rule none of whose
     * actions is for the student (a forum post, a message to a teacher) owes them nothing.
     *
     * @param notificationconditionplugin $subplugin The condition whose observer saw the assignment
     * @param int $courseid Course id
     * @param int $userid The student
     * @param \Closure $startdate Returns when the trigger is due, or null or false for no trigger; called only for a
     *                            student who qualifies, so it may write what the trigger needs
     * @return bool Whether a trigger was written
     */
    public static function schedule_late_user_trigger(
        notificationconditionplugin $subplugin,
        int $courseid,
        int $userid,
        \Closure $startdate
    ): bool {
        global $DB;

        $ruleid = (int) $subplugin->rule->id;
        // The accounts get_usersbycourse() lets a generic notification reach.
        if (!$DB->record_exists('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0])) {
            return false;
        }

        if (
            !self::owes_late_run($ruleid, $courseid, $userid, (int) $subplugin->rule->timesfired)
            || self::is_ruleoff($ruleid, $userid, $courseid, fn(): int => self::now())
            || !rule::create_instance($ruleid)->has_action_for($userid)
        ) {
            return false;
        }

        $due = $startdate();
        if ($due === null || $due === false) {
            return false;
        }
        $due = (int) $due;
        $conditionid = (int) $subplugin->get_id();
        $pending = $DB->get_records_sql(
            'SELECT id, startdate, conditionid
               FROM {notificationsagent_triggers}
              WHERE ruleid = :ruleid AND courseid = :courseid AND userid = :userid
           ORDER BY startdate DESC, conditionid DESC',
            ['ruleid' => $ruleid, 'courseid' => $courseid, 'userid' => $userid],
            0,
            1
        );
        $pending = reset($pending);
        if ($pending && (int) $pending->startdate > $due) {
            $due = (int) $pending->startdate;
            $conditionid = (int) $pending->conditionid;
        }

        self::set_time_trigger(
            ['(userid = ? AND courseid = ? AND ruleid = ?)'],
            [[
                'userid' => $userid,
                'courseid' => $courseid,
                'startdate' => $due,
                'conditionid' => $conditionid,
                'ruleid' => $ruleid,
            ]],
            [$userid, $courseid, $ruleid]
        );

        return true;
    }

    /**
     * Record for a student who joins a course the latest event a condition recorded there, for the course or for a classmate.
     *
     * For a condition whose rows are the one record of an event ({@see notificationconditionplugin::is_known_by_event_only()}):
     * joining is no such event, so there is nothing to tell a newcomer that the others were not told of.
     *
     * @param notificationconditionplugin $subplugin The condition
     * @param int $courseid Course id
     * @param int $userid The student
     * @return bool Whether there was an event to record
     */
    public static function copy_recorded_event(notificationconditionplugin $subplugin, int $courseid, int $userid): bool {
        global $DB;

        $conditionid = (int) $subplugin->get_id();
        $recorded = (int) $DB->get_field(
            'notificationsagent_cache',
            'MAX(startdate)',
            ['conditionid' => $conditionid, 'courseid' => $courseid]
        );
        if (!$recorded) {
            return false;
        }
        self::set_timer_cache(...self::replace_rows($conditionid, $courseid, [$userid], [$userid => [
            'userid' => $userid,
            'courseid' => $courseid,
            'startdate' => $recorded,
            'pluginname' => $subplugin->get_subtype(),
            'conditionid' => $conditionid,
        ]]));

        return true;
    }

    /**
     * Whether a generic rule's notification went out in the course more often than this student was sent it.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course id
     * @param int $userid The student
     * @param int $timesfired How many times the rule fires
     * @return bool
     */
    public static function owes_late_run(int $ruleid, int $courseid, int $userid, int $timesfired): bool {
        global $DB;

        $sentout = $DB->get_field('notificationsagent_launched', 'timesfired', [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
            'userid' => self::GENERIC_USERID,
        ]);
        if ($sentout === false) {
            return false;
        }
        $owed = min((int) $sentout, $timesfired);

        return rule::get_times_sent($ruleid, $courseid, $userid) < $owed;
    }

    /**
     * Drop what is scheduled and cached for one user of a rule in a course.
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course id
     * @param int $userid User id
     * @return void
     */
    public static function forget_user(int $ruleid, int $courseid, int $userid): void {
        global $DB;

        $params = ['ruleid' => $ruleid, 'courseid' => $courseid, 'userid' => $userid];
        $DB->delete_records('notificationsagent_triggers', $params);
        $DB->delete_records_select(
            'notificationsagent_cache',
            'courseid = :courseid AND userid = :userid
             AND conditionid IN (SELECT id FROM {notificationsagent_condition} WHERE ruleid = :ruleid)',
            $params
        );
    }

    /**
     * Whether a course is over: its end date has passed or, with none, it began longer ago than a course of the site lasts.
     *
     * @param int $courseid Course id
     * @return bool
     */
    public static function is_course_over(int $courseid): bool {
        $dates = helper::get_course_dates($courseid);
        $lasts = (int) get_config('moodlecourse', 'courseduration') ?: YEARSECS;

        return ((int) $dates->enddate ?: (int) $dates->startdate + $lasts) <= self::now();
    }

    /**
     * Whether a catch-up leaves an element of a rule alone in a course: it is not the element's to wake, or comes too late.
     *
     * Nothing is scheduled by itself in a course whose end date has passed, whatever the rule asks. Without an end date only
     * the rule can tell, by the age of its dates.
     *
     * The tasks and the rebuilds nobody asked for in the rule's editor schedule what is still to come and what passed
     * in the last week; a course that began a year ago is not told so because its category got a rule today. A moment
     * from before the upgrade that brought the daily catch-up is left alone, so no old rule starts to send by itself.
     * A save of the rule in its course has no such limit.
     *
     * The question is the rule's, whichever condition or exception is scheduled: every one of them brings the whole
     * rule to be evaluated, and the past dates would be found true. A rule with several dates is due at the latest, so
     * one that is not missed is enough.
     *
     * What a student did, or did not do, is news whenever the course began: a condition about each student is asked no
     * age. It is that student's alone, though. In a rule with one ({@see rule::is_about_each_student()}) the days of the
     * week, an exception or a restriction bring nobody: a category may hold years of courses, and each student is woken by
     * what they do. Only a date of the course itself, which tells that the course is under way, schedules its class.
     *
     * A rule with neither, of days of the week or of a restriction alone, has the course to go by: outside the course it was
     * written in it needs an end date still to come, or a start since the upgrade and no longer ago than a course lasts.
     *
     * @param notificationconditionplugin $subplugin The condition or exception to schedule
     * @param evaluationcontext $context Its evaluation context, with the course set
     * @return bool
     */
    private static function is_missed_moment(notificationconditionplugin $subplugin, evaluationcontext $context): bool {
        if (!$context->is_catchup()) {
            return false;
        }
        $courseid = (int) $context->get_courseid();
        $dates = helper::get_course_dates($courseid);
        if ($dates->enddate && self::is_course_over($courseid)) {
            return true;
        }
        $rule = $context->get_rule() ?? rule::create_instance((int) $subplugin->rule->id);
        if (!$rule) {
            return false;
        }
        // A task asks for each course of the rule with the same context.
        $context->set_rule($rule);

        if (!$subplugin->is_generic() && isset($rule->get_conditions()[$subplugin->get_id()])) {
            return false;
        }

        $abouteach = $rule->is_about_each_student();
        $leave = $abouteach;
        $upgraded = (int) get_config('local_notificationsagent', 'catchupsince');
        foreach ($rule->get_conditions() as $condition) {
            if ($abouteach && $condition->is_same_in_every_course()) {
                continue;
            }
            $asked = clone $context;
            $asked->set_params($condition->get_parameters());
            $asked->set_complementary(false);
            $moment = $condition->get_moment($asked);
            if ($moment === null) {
                continue;
            }
            $since = $condition->has_deadline() ? $upgraded : max($upgraded, self::now() - WEEKSECS);
            if ($moment >= $since) {
                return false;
            }
            $leave = true;
        }
        if ($leave || $dates->enddate || (int) $rule->get_default_context() === $courseid) {
            return $leave;
        }

        return $dates->startdate < $upgraded || self::is_course_over($courseid);
    }

    /**
     *  Generate cache and triggers function.
     *
     * While the rule waits out its interval for a user, only the cache is written: what happens meanwhile is read
     * when the interval ends. A catch-up and a rebuild leave alone a condition whose rows are the one record of an event.
     * What a student did brings back a rule that had stopped for them ({@see self::is_ruleoff()}).
     *
     * @param object $subplugin
     * @param evaluationcontext $context
     * @param bool $duringrebuild Skip rebuild-in-progress guard when called from adhoc rebuild
     * @return void
     */
    public static function generate_cache_triggers($subplugin, $context, bool $duringrebuild = false) {
        global $DB;

        $courseid = $context->get_courseid();
        if ($courseid != SITEID && !self::is_course_visible_for_rules($courseid)) {
            return;
        }

        if (
            !$duringrebuild
            && self::is_rebuild_in_progress($subplugin->rule->id, $courseid)
        ) {
            return;
        }

        // The tasks bring every course of a category, and the engine would skip the rule there.
        if ($subplugin->names_activity_of_another_course((int) $courseid)) {
            return;
        }

        $coursecontext = \context_course::instance($courseid);
        $contextuser = $context->get_userid();  // 0 or userid>0
        $rulecreatedby = $subplugin->rule->createdby;
        // Avoid to set triggers for event or cron triggered by users who don't own the rule.
        // Decided before the transaction opens: a return inside it would leave it open.
        if (
            $contextuser > 0 && $contextuser != $rulecreatedby
            && !has_capability(
                'local/notificationsagent:managecourserule',
                $coursecontext,
                $rulecreatedby
            )
        ) {
            return;
        }

        // Whoever a task would not schedule, an event does not either: a co-teacher who opens the course, somebody
        // whose enrolment ended.
        $ownermanages = has_capability('local/notificationsagent:managecourserule', $coursecontext, $rulecreatedby);
        if ($contextuser > 0 && $ownermanages && !self::is_course_student((int) $contextuser, $coursecontext)) {
            return;
        }
        $ruleid = $subplugin->rule->id;
        if ($subplugin::NAME === self::CONDITION_AVAILABILITY && rule::restricts_audience($ruleid)) {
            return;
        }
        if (($context->is_catchup() || $duringrebuild) && $subplugin->is_known_by_event_only()) {
            return;
        }
        if (self::is_missed_moment($subplugin, $context)) {
            return;
        }

        if (!$ownermanages) {
            // If $USER has student role, only generate triggers for its.
            $userids = [$rulecreatedby];
        } else if ($subplugin->is_generic() && rule::is_rule_generic($ruleid)) {
            $userids = [self::GENERIC_USERID];
        } else {
            // Student or user is from event or cron per user.
            $userids = $contextuser > 0 ? [$contextuser] : array_keys(self::get_usersbycourse($coursecontext));
        }

        $userslimit = rule::get_limit_reached_by_users($courseid, $ruleid, $subplugin->rule->timesfired, $userids);
        $written = [];
        $insertdata = [];
        // A task asks for each course with the same context: a student left in it would be read as the next course's event.
        $context = clone $context;
        foreach ($userids as $userid) {
            if ($userslimit[$userid]) {
                continue;
            }
            $written[] = $userid;
            $context->set_userid($userid);
            $cache = $subplugin->estimate_next_time($context);
            if (!empty($cache)) {
                $insertdata[$userid] = [
                    'userid' => $userid,
                    'courseid' => $courseid,
                    'startdate' => $cache,
                    'pluginname' => $subplugin->get_subtype(),
                    'conditionid' => $subplugin->get_id(),
                    'ruleid' => $ruleid,
                ];
            }
        }

        $theirs = $contextuser > 0 && !$context->is_catchup();
        $news = function (int $userid) use ($subplugin, $context, $insertdata, $theirs): int {
            if (!isset($insertdata[$userid])) {
                return 0;
            }
            if ($theirs) {
                return self::now();
            }
            if ($subplugin->get_iscomplementary()) {
                return 0;
            }
            $asked = clone $context;
            $asked->set_userid($userid);
            return (int) $subplugin->get_news_moment($asked);
        };
        $transaction = $DB->start_delegated_transaction();
        foreach (array_chunk($written, self::CHUNK) as $chunk) {
            self::set_timer_cache(...self::replace_rows($subplugin->get_id(), $courseid, $chunk, $insertdata));
            $free = array_diff($chunk, self::get_users_ruleoff($ruleid, $courseid, $chunk, $news));
            if ($free) {
                self::set_time_trigger(...self::replace_rows($subplugin->get_id(), $courseid, $free, $insertdata));
            }
        }
        self::consolidate_rule_triggers($ruleid, $courseid, $written, $news);

        $transaction->allow_commit();
    }

    /**
     * The arguments of {@see self::set_timer_cache()} and {@see self::set_time_trigger()} that replace the rows of a
     * condition for some users.
     *
     * @param int $conditionid Condition id
     * @param int $courseid Course id
     * @param int[] $userids Users whose rows go
     * @param array $rows New rows by user id; a user without one is left with none
     * @return array
     */
    private static function replace_rows($conditionid, $courseid, array $userids, array $rows): array {
        global $DB;

        [$usersql, $params] = $DB->get_in_or_equal(array_values($userids));

        return [
            ["(courseid = ? AND conditionid = ? AND userid {$usersql})"],
            array_values(array_intersect_key($rows, array_flip($userids))),
            array_merge([$courseid, $conditionid], $params),
        ];
    }

    /**
     * Consolidate triggers for a rule and course into one row per user.
     *
     * Uses the maximum startdate across all condition cache entries for the rule,
     * matching the behaviour of save_form_triggers().
     *
     * @param int $ruleid Rule identifier
     * @param int $courseid Course identifier
     * @param int[]|null $userids The users whose rows changed; null for everybody
     * @param \Closure|null $news When what brings a user happened ({@see self::is_ruleoff()})
     * @return void
     */
    public static function consolidate_rule_triggers(
        $ruleid,
        $courseid,
        ?array $userids = null,
        ?\Closure $news = null
    ) {
        global $DB;

        if ($userids !== null && count($userids) > self::CHUNK) {
            foreach (array_chunk($userids, self::CHUNK) as $chunk) {
                self::consolidate_rule_triggers($ruleid, $courseid, $chunk, $news);
            }
            return;
        }
        if ($userids === []) {
            return;
        }
        [$usersql, $userparams] = $userids === null
            ? ['> :nobody', ['nobody' => self::GENERIC_USERID - 1]]
            : $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'user');

        $sql = "SELECT nc.userid, nc.conditionid, nc.startdate
                  FROM {notificationsagent_cache} nc
                  JOIN {notificationsagent_condition} ncond ON ncond.id = nc.conditionid
                 WHERE ncond.ruleid = :ruleid
                   AND nc.courseid = :courseid
                   AND nc.startdate IS NOT NULL
                   AND nc.userid {$usersql}
              ORDER BY nc.userid, nc.startdate DESC, nc.conditionid DESC";

        $cacherecords = $DB->get_recordset_sql($sql, [
            'ruleid' => $ruleid,
            'courseid' => $courseid,
        ] + $userparams);

        $consolidated = [];
        foreach ($cacherecords as $record) {
            if (
                !isset($consolidated[$record->userid])
                || $record->startdate > $consolidated[$record->userid]->startdate
            ) {
                $consolidated[$record->userid] = $record;
            }
        }
        $cacherecords->close();

        foreach ($consolidated as $userid => $record) {
            if (
                (int) $userid === self::GENERIC_USERID
                && !rule::is_rule_generic($ruleid)
            ) {
                continue;
            }
            if (self::is_ruleoff($ruleid, $userid, $courseid, $news)) {
                continue;
            }

            $DB->delete_records('notificationsagent_triggers', [
                'ruleid' => $ruleid,
                'courseid' => $courseid,
                'userid' => $userid,
            ]);

            $DB->insert_record('notificationsagent_triggers', (object) [
                'userid' => $userid,
                'courseid' => $courseid,
                'startdate' => $record->startdate,
                'conditionid' => $record->conditionid,
                'ruleid' => $ruleid,
            ]);
        }
    }

    /**
     * Get course module dates by condition.
     *
     * @param int $cmid The course module ID
     *
     * @return stdClass The dates of the course module
     */
    public static function notificationsagent_condition_get_cm_dates($cmid) {
        // Table :course modules.
        global $DB;

        $dates = new stdClass();
        $dates->timestart = null;
        $dates->timeend = null;

        $line = '';
        $starttimequery = "
                    SELECT mcm.id, instance, module, mm.name, mcm.course
                      FROM {course_modules} mcm
                      JOIN {modules} mm ON mm.id = mcm.module
                     WHERE mcm.id = :cmid";

        if ($modtype = $DB->get_record_sql($starttimequery, ['cmid' => $cmid])) {
            $config = get_config('local_notificationsagent', 'startdate');
            $array = explode("\n", $config);

            foreach (preg_grep('/\b' . preg_quote($modtype->name, '/') . '\b/i', $array) as $value) {
                $line = $value;
            }

            if (!empty($line)) {
                // The setting is free text an administrator edits: each name is checked against the schema
                // before it reaches the statement, and a line that fails is read as having no dates.
                $datatables = array_map('trim', explode("|", $line));
                $table = $datatables[1] ?? '';
                $columns = [];
                foreach ([2 => 'timestart', 3 => 'timeend'] as $position => $alias) {
                    $column = $datatables[$position] ?? '';
                    if ($column !== '') {
                        $columns[$alias] = $column;
                    }
                }

                $identifier = '/^[a-z][a-z0-9_]*$/';
                $manager = $DB->get_manager();
                $valid = $columns !== [] && preg_match($identifier, $table) && $manager->table_exists($table);
                foreach ($columns as $column) {
                    $valid = $valid && preg_match($identifier, $column) && $manager->field_exists($table, $column);
                }

                if ($valid) {
                    $select = [];
                    foreach ($columns as $alias => $column) {
                        $select[] = "{$column} AS {$alias}";
                    }
                    $found = $DB->get_record_sql(
                        'SELECT ' . implode(', ', $select) . ' FROM {' . $table . '} WHERE id = :instance',
                        ['instance' => $modtype->instance]
                    );
                    if ($found) {
                        $dates = $found;
                    }
                }
            }

            if (empty($dates->timestart)) {
                if ($course = helper::get_course_dates($modtype->course)) {
                    $dates->timestart = $course->startdate;
                }
            }

            if (empty($dates->timeend)) {
                if ($course = helper::get_course_dates($modtype->course)) {
                    $dates->timeend = $course->enddate;
                }
            }
        }

        return $dates;
    }

    /**
     *  Is the rule off?
     *
     * A mark with no date is that of a rule that had stopped before an upgrade. It ends with news of the user's from after
     * it and after the upgrade: an event of theirs, or what a task found, where the condition knows when that happened.
     *
     * @param int $ruleid Rule id
     * @param int $userid User id
     * @param int $courseid Course id
     * @param \Closure|null $news Given a user id, when the news that brings the user happened; 0 for none
     *
     * @return bool
     */
    public static function is_ruleoff($ruleid, $userid, $courseid, ?\Closure $news = null) {
        return self::get_users_ruleoff($ruleid, $courseid, [$userid], $news) !== [];
    }

    /**
     * Which of the users the rule is waiting out its interval for ({@see self::is_ruleoff()}).
     *
     * @param int $ruleid Rule id
     * @param int $courseid Course id
     * @param int[] $userids User ids, at most {@see self::CHUNK}
     * @param \Closure|null $news Given a user id, when the news that brings the user happened; 0 for none
     * @return int[]
     */
    private static function get_users_ruleoff($ruleid, $courseid, array $userids, ?\Closure $news): array {
        global $DB;

        [$usersql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'user');

        $marks = $DB->get_records_select(
            'notificationsagent_triggers',
            "ruleid = :ruleid AND courseid = :courseid AND ruleoff IS NOT NULL AND userid {$usersql}",
            ['ruleid' => $ruleid, 'courseid' => $courseid] + $params,
            '',
            'id, userid, startdate, ruleoff'
        );
        $upgraded = (int) get_config('local_notificationsagent', 'catchupsince');
        $off = [];
        foreach ($marks as $mark) {
            $happened = $mark->startdate === null && $news ? $news((int) $mark->userid) : 0;
            if ($happened <= $mark->ruleoff || $happened < $upgraded) {
                $off[$mark->userid] = (int) $mark->userid;
            }
        }

        return $off;
    }

    /**
     * Get triggers to evaluate: the ones due, the oldest first.
     *
     * There is no lower bound. A trigger of a hidden course or a paused rule stays due until it can run, and every
     * trigger the cron reads is deleted or gets a later date ({@see task\notificationsagent_trigger_cron::execute()}),
     * so the ones behind it are read next.
     *
     * @param int $timestarted
     *
     * @return array Triggers
     */
    public static function get_triggersbytimeinterval($timestarted) {
        global $DB;

        // Get max_rules_cron.
        $maxrulescron = get_config('local_notificationsagent', 'max_rules_cron');
        \local_notificationsagent\helper\helper::custom_mtrace("Task max_rules_cron-> " . $maxrulescron);

        $rulesidquery = '
                    SELECT nt.id, nt.ruleid, nt.conditionid, nt.courseid, nt.userid, nt.startdate
                      FROM {notificationsagent_triggers} nt
                      JOIN {notificationsagent_rule} nr ON nr.id = nt.ruleid AND nr.status = 0
                      JOIN {course} c ON c.id = nt.courseid AND c.visible = 1
                     WHERE nt.startdate <= :timestarted
                       AND nt.courseid != :courseid
                    ORDER BY nt.startdate ASC, nt.id ASC
        ';

        return $DB->get_records_sql(
            $rulesidquery,
            [
                'timestarted' => $timestarted,
                'courseid' => SITEID,
            ],
            0,
            $maxrulescron
        );
    }

    /**
     * Get supported course modules .
     *
     * @param int $cmid The course module ID
     * @param int $courseid The course ID
     *
     * @return bool Whether the module is supported
     */
    public static function supported_cm($cmid, $courseid) {
        $supported = false;

        $fastmodinfo = get_fast_modinfo($courseid);
        $checkcm = $fastmodinfo->cms[$cmid] ?? null;

        if ($checkcm) {
            $modname = $checkcm->modname;
            $config = get_config('local_notificationsagent', 'startdate');
            $array = explode("\n", $config);

            foreach (preg_grep('/\b' . $modname . '\b/i', $array) as $value) {
                $supported = true;
            }
        }

        return $supported;
    }

    /**
     * Deletes cache and triggers records for a given user and a list of condition IDs.
     *
     * @param array $conditionids An array of condition IDs to delete.
     * @param int $userid The user ID whose cache records to delete.
     *
     * @return void
     */
    public static function bulk_delete_conditions_by_userid($conditionids, $userid) {
        global $DB;

        if (!empty($conditionids)) {
            [$conditionsql, $params] = $DB->get_in_or_equal($conditionids, SQL_PARAMS_NAMED);
            $params = ['userid' => $userid] + $params;

            $DB->delete_records_select(
                'notificationsagent_cache',
                "userid = :userid AND conditionid {$conditionsql}",
                $params
            );
            $DB->delete_records_select(
                'notificationsagent_triggers',
                "userid = :userid AND conditionid {$conditionsql}",
                $params
            );
        }
    }

    /**
     * Evaluate the result of an expression based on the given operator.
     *
     * @param string $operator The operator to be used in the expression.
     * @param float $a The first operand in the expression.
     * @param float $b The second operand in the expression.
     *
     * @return  bool           The result of the evaluation.
     */
    public static function evaluate_expression($operator, $a, $b) {
        switch ($operator) {
            case '=':
                return $a == $b;
            case '!=':
                return $a != $b;
            case '>':
                return $a > $b;
            case '<':
                return $a < $b;
            case '>=':
                return $a >= $b;
            case '<=':
                return $a <= $b;
            default:
                return false;
        }
    }

    /**
     * Get rules by course id
     *
     * @param int $courseid Course id
     *
     * @return array $rules
     */
    public static function get_rules_by_course($courseid) {
        global $DB;

        $sql = 'SELECT nr.id as ruleid, nctx.id as contextid
                    FROM {notificationsagent_rule} nr
                    JOIN {notificationsagent_context} nctx ON nctx.ruleid = nr.id
                WHERE nr.template = 1
                    AND (nctx.contextid = :coursecontextid AND nctx.objectid = :courseid)
        ';
        $rules = $DB->get_records_sql(
            $sql,
            [
                'coursecontextid' => CONTEXT_COURSE,
                'courseid' => $courseid,
            ]
        );

        return $rules;
    }

    /**
     * Delete all tables when course is deleted
     *
     * @param int $courseid
     *
     * @return  bool The result of the evaluation.
     */
    public static function delete_all_by_course($courseid) {
        global $DB;

        $DB->delete_records('notificationsagent_bootstrap', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_cache', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_cmview', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_crseview', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_launched', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_report', ['courseid' => $courseid]);
        $DB->delete_records('notificationsagent_triggers', ['courseid' => $courseid]);

        // Every rule assigned to the course, of every type, loses that assignment; a rule left with none
        // is erased whole.
        rule_eraser::detach_context(CONTEXT_COURSE, (int) $courseid);
    }
}
