# External security audit, 2026-12-07

An external audit of the fork at `MOODLE_503_STABLE` 620b6b4, received 2026-12-07: fourteen findings, SEC-01 to SEC-14, several with numbered
sub-items. Each was verified against the source with a control, then fixed on the branch `fix/external-audit-2026-12-07`. Verdict line numbers are
those of 620b6b4; fix line numbers are those of the branch. Mutation gates are in `mutations/gates.conf`, section "External audit 2026-12-07" (tags in
brackets). The earlier record, `docs/security-sweep-2026-12-06.md` (D1-D13, r1-r8, A1-A5), still applies; its rule functions in `classes/rule.php` are
the ones the fixes reuse or extend.

| Id | Finding | Auditor | Verdict | Status |
|---|---|---|---|---|
| SEC-01 | Second-order SQL injection through `sql_cast_char2int()` of a stored `time` | critical | confirmed (restore door) | fixed |
| SEC-02 | Stored XSS through `{{{ type_lang }}}` in `index.mustache` | critical | partly: attribute breakout only | fixed |
| SEC-03 | DOM XSS in modal titles; the import decodes entities after cleaning | high | a confirmed; b partly | fixed |
| SEC-04 | A clone takes over or deletes the source rule's availability row | high | confirmed | fixed |
| SEC-05 | The system report opens on any context the client names | high | confirmed | fixed |
| SEC-06 | The availability editor shows hidden data and works as an oracle | high | confirmed; (e) partly | fixed |
| SEC-07 | Calendar conditions list every course event of the site; any event id validates | high | confirmed | fixed |
| SEC-08 | The ac observer pauses ac rules of every course and mails another course's name | high | confirmed | fixed |
| SEC-09 | Run-time authorisation gaps in `owner_may_execute()` and missing core capabilities | medium | partly | fixed |
| SEC-10 | `content::get_plugin_ui()` asks no capability; pickers list hidden items | medium | confirmed | fixed |
| SEC-11 | Assignment moves the default context; template creation; disabled subplugins; restore bounds | medium | confirmed / partly | fixed |
| SEC-12 | SQL built from the `startdate` admin setting | medium | partly (admin only) | fixed |
| SEC-13 | `index.php` builds the category tree for every visitor | medium | partly (cost only) | fixed |
| SEC-14 | Hardening (nine items) | low | 14.9 guard refuted; rest confirmed or partly | fixed, 14.9 guard kept out |

## SEC-01 (critical) Second-order SQL injection through `sql_cast_char2int()`

- Claim: the `time` parameter of a stored condition is spliced into SQL in `forumnoreply` and `activitylastsend`; a teacher restores an `.mbz` with
  SQL in it and the cron runs it.
- Verdict: confirmed, through the restore door only. The restore wrote `parameters` raw (restore class :205); `update_after_restore()` remaps the cmid
  only, and `restore_verdict()` reached `notificationplugin::validation()` (:423-451), which checks the cmid only. Sinks: `forumnoreply.php:323` and
  `activitylastsend.php:283`; core's `sql_cast_char2int()` does not quote. `activitymodified.php:247` takes system integers and is not reachable. The
  form and the import write numbers there.
- Fix, two layers. Sinks: `forumnoreply::get_unanswered_threads()` refuses a non-integer time (`is_plain_integer()`, :311) and binds `:threshold`
  (:332); `activitylastsend::get_cmidfiles()` binds `:threshold` (:294) and `$limitnum`; `activitymodified` binds `:mintime` (:255). Decision:
  `rule::parameters_well_formed()` (:3307) refuses stored time, activity, days, hours and minutes that are not whole numbers, and parameters that are
  not JSON. `rule::restore_verdict()` asks it, so resume asks it too (`require_resume_allowed()`); the restore drops a rule whose rows fail
  `rule::stored_elements_well_formed()` (:3278) before deciding it (`drop_malformed_rules()`, restore :460).
- Tests: `test_get_unanswered_threads_refuses_non_integer_time`, `test_get_cmidfiles_refuses_non_integer_time`,
  `test_get_any_new_content_refuses_non_integer_time`, `test_resume_refuses_a_parameter_that_is_not_a_number` (`tests/rule_access_test.php`),
  `test_restore_refuses_a_parameter_that_is_not_a_number` (`tests/backup/backup_restore_test.php`).
- Gates: [SEC01_forumnoreply_time_unchecked, SEC01_activitylastsend_time_unchecked, SEC01_activitymodified_time_unchecked,
  SEC01_parameters_integer_not_checked, SEC01_restore_verdict_skips_parameter_check, SEC01_stored_elements_skip_parameter_check,
  SEC01_restore_keeps_malformed_rules]. The not-JSON branch of `parameters_well_formed()` has no gate.

## SEC-02 (critical) Stored XSS through `{{{ type_lang }}}`

- Claim: in the site view, a course short name or a user's name reaches `index.mustache` triple-stashed, in text and inside attributes.
- Verdict: partly. The text position is not reachable (names are `PARAM_NOTAGS`, the short name `PARAM_TEXT`), and `id`, `type`, `status` are integers
  or constants. Confirmed: the attribute breakout at `index.mustache:240` (`data-type="{{{ type_lang }}}"` on the unshare-all link), whose value is
  `cardsharedby` built from the raw full name and short name (`rule.php:2647-2658`). Attacker: a teacher (own name) or editing teacher (short name)
  who can share; victim: the administrator reviewing shared rules.
- Fix: every scalar in `templates/index.mustache`, `assign.mustache` and `modal/delete.mustache` is double-stashed; only `{{{ name }}}` (`format_text()` output)
  and `{{{ output_categoriescourses }}}` stay triple. URLs are passed as `->out(false)` so the template escapes them once.
  `rule::get_coursename_and_username_by_rule()` formats the short name (`format_string(..., ['escape' => false])`, :2726).
- Tests (`tests/page_hardening_test.php` unless noted): `test_templates_triple_stash_only_the_allowed_expressions`,
  `test_triple_stash_scan_sees_the_expressions_it_allows`, `test_index_template_escapes_the_type_label_in_attributes`,
  `test_index_builds_the_assign_modal_for_the_site_view_only`, `test_shared_by_label_formats_the_course_short_name` (`tests/rule_access_test.php`).
- Gates: [SEC02_index_template_type_label_raw, SEC02_index_template_status_label_raw, SEC02_index_template_edit_url_raw,
  SEC02_assign_template_url_raw, SEC02_modal_delete_template_id_raw, SEC02_index_url_double_escaped, SEC02_shared_by_label_unformatted].

## SEC-03 (high) DOM XSS in modal titles; import decodes after cleaning

- Claim: (a) five rule modals put the card's decoded `.name` into an HTML title; (b) `import_form::sanitise_import_data()` runs
  `html_entity_decode(format_text(...))` on every parameter.
- Verdict (a): confirmed. `delete.js:66`, `share.js:86`, `shareall.js:75`, `unshareall.js:75`, `update_status.js:86` read the decoded name; core's
  modal sets the title as HTML. `delete.js` also inserted the decoded type label. Victim: a co-teacher, manager or administrator opening the modal on
  another user's rule.
- Verdict (b): partly. The invariant was broken (`import_form.php:149`; only the title was re-cleaned, D11), but every sink of the decoded text
  formats it. Functional defect found: the decoded `<!-- pagebreak -->` separator no longer split messages.
- Fix (a): each modal is created without a title and sets it with `modal.getTitle().text(...)` (`delete.js:76`, `share.js:107`, `shareall.js:85`,
  `unshareall.js:85`, `update_status.js:107`); `amd/build` rebuilt. Fix (b): `sanitise_import_data()` (:136) decodes nothing; editor text goes through
  `clean_text()` with its format, plain strings through `PARAM_TEXT`, runtime parts through `PARAM_INT`; the title's second clean of D11 is removed, since
  this `PARAM_TEXT` cleans the title first and nothing decodes it after (gate D11_import_title_not_cleaned now removes the `PARAM_TEXT`).
- Tests: `test_rule_modals_set_the_title_as_text` (source scan, `tests/page_hardening_test.php`);
  `test_sanitise_import_data_cleans_by_type_without_decoding`, `test_import_rule_stores_text_and_keeps_the_pagebreak_separator`
  (`tests/form/import_form_test.php`). No Behat scenario.
- Gates: [SEC03a_modal_title_html_delete, SEC03a_modal_title_html_share, SEC03a_modal_title_html_shareall, SEC03a_modal_title_html_unshareall,
  SEC03a_modal_title_html_update_status, SEC03a_modal_title_in_create, SEC03b_import_text_decoded, SEC03b_import_editor_not_cleaned,
  SEC03b_import_runtime_not_integer].

## SEC-04 (high) A clone takes over or deletes the source rule's availability row

- Claim: `editrule.php?action=clone` loads the source's ac row, and `save_form_ac()` saves with that row's id and an UPDATE, so the clone deletes the
  source's restrictions or moves the row to itself.
- Verdict: confirmed (static trace). `save_form_ac()` used `get_ac()->id` with UPDATE (`rule.php:1691`) while `is_new()` is true for a clone (:429).
  Cleared tree: the source's row and its cache rows deleted; kept tree: the row's `ruleid` rewritten to the clone. A teacher cloning a forced rule or
  an assigned template strips its restriction everywhere. Conditions, exceptions and actions were not affected (D2).
- Fix: `rule::save_form_ac()` (:1756) inserts for a new rule or a clone (`$this->is_new() ? null : $this->get_ac()`). Defence in depth:
  `notificationplugin::insert_update_delete()` (:503) refuses an UPDATE or DELETE of a row whose `ruleid` is not the saving rule's.
- Tests (`tests/rule_access_test.php`): `test_clone_leaves_the_source_availability_row_alone`, `test_element_save_refuses_a_row_of_another_rule`.
- Gates: [SEC04_clone_updates_source_ac, SEC04_element_save_other_rule_row].

## SEC-05 (high) The system report opens on any context

- Claim: the report filters by course only at course level and checks its capabilities on the context the client gives, so a category or module
  context returns every row of the site, downloadable.
- Verdict: confirmed. `systemreports/rules.php:66-75` (`add_security_conditions()`), :83-92 (`can_view_all()`), :105-109 (`can_view()`, no level
  check). Core's dynamic table and download take the context from the client. A category manager at a category context, or a course manager at a
  module context, read every row; a student at a module context reads their own rows of every course. The entity and autocomplete callbacks that read
  `$PAGE->context` were reachable only through this hole.
- Fix: `can_view()` (:115) admits only the system and course levels; `add_security_conditions()` (:73) fails closed with `1 = 0` at any other level,
  since the conditions are added before `can_view()` runs. The entity callbacks are unchanged.
- Tests (`tests/reportbuilder/local/systemreports/rules_test.php`, fixture `tests/fixtures/rules_unchecked.php`):
  `test_report_refuses_contexts_other_than_system_and_course`, `test_report_rows_are_empty_outside_system_and_course_without_the_access_check`,
  `test_opened_report_reads_the_course_rows` (control).
- Gates: [SEC05_report_opens_any_context, SEC05_report_rows_of_other_contexts].

## SEC-06 (high) The availability editor shows hidden data and works as an oracle

- Claim: core's availability editor, offered to anybody who may create rules, sends every group, grade item, activity and profile field; an own tree
  answers for hidden grades and profile fields; `custominfo` checks ids without the course and throws on malformed JSON; no check asks whether ac or
  availability is on.
- Verdict: (a), (b), (c), (d), (f) confirmed; (e) partly. Students hold `createrule` and `editrule` (`db/access.php:83-102`) while `managecourserule`
  is prohibited to them; `settabcontentavailability()` (`editrule_form.php:593-609`) checked only the site setting and the subplugin. `ac::evaluate()`
  (`ac.php:73-81`) delegates to core's grade and profile conditions, which do not ask about hidden items. `custominfo.php:212,218` looked groups and
  groupings up by id alone. (e): `customtree` and `is_empty()` threw `coding_exception` uncaught (`custominfo.php:178`, :241-260), which also aborted
  a restore step. (f): `require_elements_allowed()` (`rule.php:3062-3074`) and `restore_verdict()` (:3118) asked neither flag.
- Fix: `rule::availability_allowed(context_course, ?userid)` (:2853): site availability on, `ac` enabled, and `managecourserule` in the course. Doors:
  `editrule_form::settabcontentavailability()` (:619) shows the tree only then; `require_elements_allowed()` asks it for a non-empty tree;
  `restore_verdict()` refuses an ac row the restorer may not write; `save_form_ac()` (:1759) keeps the stored tree when the form leaves the field out;
  `ac::evaluate()` returns false unless `owner_may_use_availability()` (:104) passes the rule's owner through `availability_allowed()` (owner missing,
  deleted or suspended: false). `ac_crontask`, the trigger rebuild (`rule::rebuild_triggers_for_course()`) and a condition's save (`notificationconditionplugin::save()`) set the rule before evaluating; without it a true tree waited for the six-hourly `ac_crontask`. `custominfo` fails closed on a malformed tree (validation,
  `is_empty()`, full information) and scopes groups and groupings to the course (:220, :226).
- Tests: `test_availability_tree_needs_a_course_rule_manager`, `test_resume_asks_the_availability_right`,
  `test_editor_offers_the_availability_tree_to_a_course_rule_manager_only`, `test_save_without_the_tree_keeps_the_stored_one`
  (`tests/rule_access_test.php`); `test_restore_refuses_an_availability_tree_the_restorer_may_not_write` (`tests/backup/backup_restore_test.php`);
  `test_evaluate_requires_an_owner_allowed_to_use_availability`, `test_malformed_tree_fails_closed`,
  `test_validation_scopes_groups_and_groupings_to_the_course` (`condition/ac/tests/ac_test.php`); `test_execute`
  (`condition/ac/tests/task/ac_crontask_test.php`); `test_save_schedules_a_true_tree_for_an_owner_who_manages_rules`, `test_rebuild_schedules_a_true_tree_for_an_owner_who_manages_rules` (`condition/ac/tests/ac_test.php`).
- Gates: [SEC06_save_ac_without_the_field_rewrites, SEC06_save_tree_without_availability_right, SEC06_restore_verdict_skips_availability_right,
  SEC06_editor_offers_tree_to_everybody, SEC06_ac_group_of_another_course, SEC06_ac_grouping_of_another_course, SEC06_ac_malformed_tree_validates,
  SEC06_ac_malformed_tree_is_empty, SEC06_ac_evaluate_without_owner_check, SEC06_ac_evaluate_without_rule, SEC06_ac_evaluate_suspended_owner,
  SEC06_ac_evaluate_availability_right, SEC06_ac_crontask_without_rule, SEC06_rebuild_without_rule, SEC06_save_without_rule].

## SEC-07 (high) Calendar conditions list every course event; any event id validates

- Claim: `calendarstart` and `calendareventto` list every course event of the site to anyone who can add them (students included), and accept any
  event id.
- Verdict: confirmed, all three parts. `get_ui()` ran `eventtype IN ('course')` without the course (`calendarstart.php:193`,
  `calendareventto.php:154`), with the name unescaped in `calendareventto`; `validation()` used `calendar_get_events_by_id()` alone (:329, :261),
  reached by the save, the restore, the resume and the form; `evaluate()` and `estimate_next_time()` read the event by id unscoped (time oracle, null
  dereference on a missing event).
- Fix: one private `get_course_event($eventid, $courseid)` per condition (`calendarstart.php:352`, `calendareventto.php:281`): a positive integer id,
  `eventtype = 'course'`, and the given course. `validation()`, `evaluate()` and `estimate_next_time()` use it; `get_ui()` lists the course's own
  course events with `format_string()` names.
- Tests: `test_event_is_scoped_to_the_course` (`condition/calendarstart/tests/calendarstart_test.php`,
  `condition/calendareventto/tests/calendareventto_test.php`).
- Gates: [SEC07_calendarstart_event_of_another_course, SEC07_calendarstart_event_of_any_type, SEC07_calendarstart_picker_all_courses,
  SEC07_calendarstart_picker_name_unescaped, SEC07_calendareventto_event_of_another_course, SEC07_calendareventto_event_of_any_type,
  SEC07_calendareventto_picker_all_courses, SEC07_calendareventto_picker_name_raw].

## SEC-08 (high) The ac observer pauses ac rules of every course

- Claim: on a group or grouping deletion the ac observer validates every ac condition of the site against the event's course, pauses what fails and
  mails other courses' owners the course name.
- Verdict: confirmed. `condition/ac/classes/observer.php:55-59`, :81-85 selected every ac condition without course, status or deleted filter; a
  failure paused the rule and `broken_rule_notify($event->courseid, ...)` mailed its owner course A's full name. `grouping_deleted()` did not check
  that ac is enabled. `classes/observer.php::course_module_deleted()` already had the fix.
- Fix: `broken_rule::rules_applying_to_course(int $courseid)` (`classes/local/broken_rule.php:79`, moved from `classes/observer.php`, which now calls
  it): active, non-deleted rules assigned to the course or its parent categories. Both ac events go through `pause_rules_using()`
  (`condition/ac/classes/observer.php:72`): enabled guard, rules applying to the course, only conditions whose tree names the deleted group or
  grouping, then `broken_rule::pause_and_notify()` once per rule.
- Tests: `test_rules_applying_to_course` (`tests/local/broken_rule_test.php`); `test_deleting_a_group_or_grouping_pauses_only_the_rules_that_name_it`,
  `test_disabled_condition_ignores_both_events` (`condition/ac/tests/ac_observer_test.php`).
- Gates: [SEC08_rules_applying_ignores_course, SEC08_rules_applying_ignores_parent_categories, SEC08_rules_applying_includes_paused,
  SEC08_rules_applying_includes_deleted, SEC08_ac_observer_pauses_unnamed_rules, SEC08_ac_observer_ignores_disabled_condition].

## SEC-09 (medium) Run-time authorisation gaps and missing core capabilities

- Claim: (1) a demoted owner's rules keep notifying others; (2) `owner_may_execute()` ignores a suspended account; (3) the group actions do not ask
  `moodle/course:managegroups`, `privateforummessage` does not ask the forum reply rights and ignores groups; (4) the message actions skip
  `can_send_message()`, and `usermessageagent`'s picker shows every e-mail.
- Verdict: (1) partly: only `bootstrapnotifications` and `usermessageagent` (student CAP_ALLOW) reach others, and `usermessageagent::validation()`
  read `$USER`, so an administrator's restore passed a student's rule. (2) confirmed for a suspended account; refuted for a deleted one
  (`has_capability()` is false for it). (3) partly: default roles hold `managegroups`; the forum rights and group mode were missing
  (`privateforummessage.php:156-161`, post written directly). (4) confirmed for messaging privacy (`messageagent.php:196`); the e-mail list partly
  (the picker is behind `managecourserule`).
- Fix: `notificationactionplugin::owner_may_execute(evaluationcontext, ?context $target, ?int $recipient)` (:129): false for a missing, deleted,
  suspended or `nologin` owner (:135-136), and false when the target (the recipient, else the evaluated user) is not the owner and the owner lacks
  `managecourserule` in the course (:144). `usermessageagent::execute_action()` passes its recipient (:313); its `validation()` reads the rule's owner
  (:219). `addusergroup` and `removeusergroup::check_capability()` ask `managegroups` (:134); `privateforummessage::check_capability()` asks
  `postprivatereply` and `replypost` (:164-165) and replies only in threads whose group the owner may post in (`owner_may_reply_in_group()`, :354);
  `forummessage` refuses any group mode unless the owner holds `accessallgroups` (:317-318). Both message actions return false when
  `\core_message\api::can_send_message()` refuses (`messageagent.php:196`, `usermessageagent.php:333`); the `usermessageagent` picker shows identity
  fields through `\core_user\fields::for_identity()` (:105) and active enrolments only.
- Tests: `test_demoted_owner_reaches_only_themself`, `test_owner_may_execute_asks_about_the_recipient`,
  `test_usermessageagent_of_demoted_owner_sends_to_nobody_else`, `test_owner_who_cannot_log_in_runs_nothing`, `test_deleted_owner_runs_nothing`
  (`tests/action_owner_test.php`); in `action/<name>/tests/<name>_security_test.php`: `test_owner_without_managecourserule_messages_only_themself`,
  `test_validation_reads_the_rule_owner`, `test_check_capability_needs_managegroups`, `test_check_capability_needs_the_forum_reply_rights`,
  `test_separate_groups_thread_needs_the_owner_in_its_group`, `test_separate_groups_forum_needs_accessallgroups`,
  `test_visible_groups_forum_needs_accessallgroups`, `test_blocked_owner_sends_nothing`,
  `test_picker_hides_email_without_identity_right_and_suspended_users`.
- Gates: [SEC09_owner_deleted_runs, SEC09_owner_suspended_runs, SEC09_owner_nologin_runs, SEC09_recipient_right_not_asked,
  SEC09_recipient_param_ignored, SEC09_usermessageagent_recipient_not_passed, SEC09_usermessageagent_validation_saver,
  SEC09_addusergroup_without_managegroups, SEC09_removeusergroup_without_managegroups, SEC09_privateforum_without_postprivatereply,
  SEC09_privateforum_without_replypost, SEC09_privateforum_reply_outside_owner_group, SEC09_forummessage_any_groupmode,
  SEC09_forummessage_visible_groups_open, SEC09_messageagent_ignores_messaging_privacy, SEC09_usermessageagent_messaging_privacy,
  SEC10_usermessageagent_picker_identity, SEC10_usermessageagent_picker_suspended].

## SEC-10 (medium) The editor renders any subplugin; pickers list hidden items

- Claim: (1) `content::get_plugin_ui()` renders a posted element without its capability or enabled check, so a student receives a teacher-only
  action's group and forum lists; (2) the condition and action pickers list hidden activities, forums, grade items and every group, and validation
  accepts a hidden cmid.
- Verdict: (1) confirmed, low: one caller, `editrule_form::loadjsoncontent()` (`editrule_form.php:414`); `create_instance()` accepts a disabled
  subplugin. (2) confirmed: the eight `activity*` pickers iterate `get_cms()` without `uservisible`, the forum pickers (`forumnoreply:159`,
  `forummessage:119`, `privateforummessage:114`) list hidden forums, `itemgraded:201` hidden items, `usergroupadd:153`, `addusergroup:64`,
  `removeusergroup:63` every group.
- Fix (1): `content::get_plugin_ui()` renders only an enabled subplugin (`content.php:68`) whose `check_capability()` passes in the course (:73),;
  `loadjsoncontent()` drops what it did not render. Fix (2), pickers: `uservisible` filters in the eight `activity*` conditions and the three forum
  pickers; `itemgraded` hides `is_hidden()` items without `moodle/grade:viewhidden` (`itemgraded.php:204-207`) and invisible activities; the group
  pickers list all groups only with `accessallgroups` or `managecourserule`, else the user's own (`usergroupadd.php:157-159`, `addusergroup.php:68`,
  `removeusergroup.php:67`). Save side: `notificationplugin::validation()` records the cmid it checked (`get_validated_cmid()`, :474) and
  `rule::element_valid()` (:3351) requires that activity to be `uservisible` for the user writing the element (skipped at the site course; the cron
  and observers validate without a user).
- Tests: `test_editor_renders_only_elements_the_user_may_add`, `test_save_refuses_an_activity_the_user_does_not_see` (`tests/rule_access_test.php`);
  `test_hidden_activity_is_not_offered`, `test_itemgraded_hides_hidden_items_and_activities`,
  `test_usergroupadd_lists_only_own_groups_without_the_right_to_see_all` (`condition/activitycompleted/tests/pickers_visibility_test.php`);
  `test_picker_lists_own_groups_without_managecourserule`, `test_picker_hides_forums_the_viewer_cannot_see` (action security tests).
- Gates: [SEC10_editor_renders_disabled_subplugin, SEC10_editor_renders_without_capability, SEC10_editor_keeps_unrendered_elements,
  SEC10_element_valid_skips_visibility, SEC10_validated_cmid_not_recorded, SEC10_picker_activityopen_hidden, SEC10_picker_activitysinceend_hidden,
  SEC10_picker_activitymodified_hidden, SEC10_picker_activitycompleted_hidden, SEC10_picker_activityend_hidden, SEC10_picker_activityavailable_hidden,
  SEC10_picker_activitylastsend_hidden, SEC10_picker_activitystudentend_hidden, SEC10_picker_forumnoreply_hidden, SEC10_picker_itemgraded_hidden_item,
  SEC10_picker_itemgraded_hidden_activity, SEC10_picker_usergroupadd_all_groups, SEC10_picker_addusergroup_all_groups,
  SEC10_picker_removeusergroup_all_groups, SEC10_picker_privateforum_hidden_forum, SEC10_picker_forummessage_hidden_forum].

## SEC-11 (medium) Assignment, template creation, disabled subplugins, restore bounds

- Claim: (1) assignment moves any rule's default context to the site; (2) template creation never asks `managesiterule`; (3) an UPDATE of a disabled
  subplugin's element is accepted; (4) the restore does not bound `timesfired` and `runtime`, asks no `createrule` or use setting, and decides as the
  global `$USER`.
- Verdict: (1) partly: `rule_assignment.php:67-68` deleted every row and set the default to `SITEID` for any rule, so a category manager holding
  `assignrule` and `manageallrule` moved a course rule to the site and locked its owner out; duplicate ids broke the unique index without a
  transaction. (2) confirmed for templates (`rule.php:2851-2863`); a system manager created site templates. (3) confirmed, low (`rule.php:3031-3033`,
  INSERT only). (4) confirmed: no cap at restore :131, runtime 0 or negative with `timesfired > 1` at :132; an asynchronous restore or course copy
  runs in the cron as another user.
- Fix: (1) `rule_assignment` keeps the rule's own default context (:71, :77), deduplicates both id lists (:72-73) and writes in a delegated
  transaction (:75-102). (2) `rule::require_create_allowed()` (:2958) requires the site course and `managesiterule` for a template; `share_rule_all`
  asks it before cloning into a template (`share_rule_all.php:102`). (3) `require_elements_allowed()` (:3118) requires an enabled subplugin for an
  UPDATE as for an INSERT; a DELETE stays allowed. (4) The restore clamps `timesfired` to `[MINIMUM_EXECUTION, MAXIMUM_EXECUTION]` and `runtime` to 0
  or more (restore :140-141); `restore_verdict()` leaves a repeating rule without runtime paused; a restorer without `createrule` or the use setting
  (`rule::use_allowed(context, ?userid)`, :2833) restores no rule (restore :103-107); `decide_restored_rules()` (restore :350) switches the session to
  the restore's user and passes their id to `restore_verdict()`.
- Tests: `test_set_rule_assigned_contexts_keeps_the_default_row`, `test_template_needs_the_site_rule_manager`,
  `test_update_of_a_disabled_subplugin_is_refused` (`tests/rule_access_test.php`); `test_template_creation_needs_managesiterule`
  (`tests/external/share_rule_all_test.php`); `test_restore_bounds_the_firing_count_and_pauses_a_rule_without_runtime`,
  `test_restore_asks_the_restorer_createrule`, `test_restore_asks_the_use_setting`, `test_restore_decides_as_the_restore_user`
  (`tests/backup/backup_restore_test.php`).
- Gates: [SEC11_assignment_moves_default_row, SEC11_assignment_duplicates_default_course, SEC11_assignment_repeats_categories,
  SEC11_template_without_site_rule_manager, SEC11_share_all_template_without_site_right, SEC11_update_of_disabled_subplugin_accepted,
  SEC11_restore_skips_use_allowed, SEC11_restore_skips_createrule, SEC11_restore_timesfired_unbounded, SEC11_restore_runtime_negative,
  SEC11_verdict_resumes_repeating_rule_without_runtime, SEC11_restore_decides_as_the_session_user]. The assignment transaction has no gate.

## SEC-12 (medium) SQL from the `startdate` admin setting

- Claim: `notificationsagent_condition_get_cm_dates()` builds `SELECT <cols> FROM {<table>}` from the `PARAM_RAW` setting without identifier checks,
  and `preg_grep` without `preg_quote`.
- Verdict: partly. The setting is under `$hassiteconfig` (`settings.php:75-94`), so only an administrator writes it; the module name in the regex
  comes from `{modules}`. Hardening, as the earlier note p2-12.
- Fix: in `classes/notificationsagent.php`, each line is trimmed, table and columns must match an identifier pattern and exist (`table_exists()`,
  `field_exists()`, :934-936), otherwise the course dates are used; the module name is `preg_quote()`d (:915).
- Tests: `test_cm_dates_ignore_a_hostile_setting_line` (`tests/notificationsagent_test.php`).
- Gates: [SEC12_cm_dates_table_unchecked, SEC12_cm_dates_column_unchecked].

## SEC-13 (medium) `index.php` builds the category tree for every visitor

- Claim: `index.php` builds the whole category and course tree into a hidden modal for every visitor (cost and exposure).
- Verdict: partly. Cost confirmed (`index.php:263-271`, the modal is used only in the site view); exposure refuted (core's category visibility
  applies); `capabilities.force` was never set, so dead markup.
- Fix: the tree is built only in the site view and with `assignrule` (`index.php:265`); the modal is wrapped in `{{#iscontextsite}}`; the dead `force`
  lines are gone.
- Tests: `test_index_builds_the_assign_modal_for_the_site_view_only` (`tests/page_hardening_test.php`).
- Gates: [SEC13_index_modal_for_every_view]. The build guard itself has no gate (its effect is cost only).

## SEC-14 (low) Hardening

- 14.1 confirmed: `get_role_users(5, ...)` (`notificationsagent.php:462-476`) notified suspended and ended enrolments. Fix: `get_usersbycourse()`
  takes the student-archetype roles intersected with active enrolments (:462-491). Test `test_get_usersbycourse_requires_an_active_enrolment`
  [SEC14_usersbycourse_ignores_enrolment].
- 14.2 confirmed: no `riskbitmask`. Fix: `RISK_SPAM` on the five sender actions (`bootstrapnotifications`, `messageagent`, `usermessageagent`,
  `forummessage`, `privateforummessage`), `RISK_PERSONAL` on `exportrule` and `viewassistantreport`, `RISK_DATALOSS` on `deleterule`. Test
  `test_capabilities_declare_their_risks` [SEC14_risk_bootstrapnotifications, SEC14_risk_messageagent, SEC14_risk_usermessageagent,
  SEC14_risk_forummessage, SEC14_risk_privateforummessage, SEC14_risk_exportrule, SEC14_risk_viewassistantreport, SEC14_risk_deleterule].
- 14.3 confirmed (earlier notes p3-8, p7-5): the e-mail, username and address placeholders (`rule.php:1387-1400`, :1430-1450) ignored core's
  visibility. Fix: `rule::identity_value()` (:1499) returns a field only where core would show it to the reader (identity fields and
  `viewuseridentity`, `viewhiddenuserfields` for a hidden field, `maildisplay` or `moodle/course:useremail` for the e-mail; the user always reads
  their own); `rule::replace_placeholders(..., ?int $readerid)` (:1361) with `rule::PUBLIC_READER` for a sink with no single reader. The engine fills
  the action text for `notificationactionplugin::get_placeholder_reader()` (`forummessage`: public; `usermessageagent`: its recipient) and the report
  row as public (`replace_placeholders_for()`, `notificationsagent_engine.php:253`). Tests `test_identity_placeholders_follow_core_visibility`,
  `test_identity_placeholders_ask_viewhiddenuserfields`, `test_identity_placeholders_show_a_hidden_address_to_the_useremail_holder`,
  `test_identity_placeholders_show_a_course_members_address_to_participants_only`,
  `test_forum_post_and_report_carry_no_identity_placeholder`, `test_message_to_the_subject_keeps_their_own_email`,
  `test_message_to_another_recipient_is_filled_for_that_recipient` [SEC14_identity_value_shows_everything, SEC14_identity_own_value_unasked,
  SEC14_identity_viewuseridentity_ignored, SEC14_identity_hiddenfields_ignored, SEC14_identity_useremail_ignored,
  SEC14_identity_course_members_only_open, SEC14_identity_other_fields_by_maildisplay, SEC14_engine_report_filled_for_reader,
  SEC14_engine_action_text_unreadered, SEC14_forummessage_reader_not_public, SEC14_usermessageagent_reader_not_the_recipient].
- 14.4 confirmed: `activitylastsend::get_cmidfiles()` joined `{context}` without the level. Fix: `ctx.contextlevel = :contextlevel` (`CONTEXT_MODULE`,
  :303). Test `test_get_cmidfiles_ignores_other_context_levels` [SEC14_activitylastsend_any_context_level].
- 14.5 confirmed, low: the `sessionstart` (export, delete) and `activitystudentend` (delete) privacy providers acted on any context. Fix: they skip
  contexts that are not courses. Test `test_per_user_methods_ignore_contexts_that_are_not_courses` (both providers)
  [SEC14_sessionstart_export_any_context, SEC14_sessionstart_delete_any_context, SEC14_studentend_delete_any_context].
- 14.6 partly: `adminmanageplugins.php` accepted any `PARAM_PLUGIN` subtype (administrator only). Fix: only `notificationscondition` and
  `notificationsaction`, before any change (:46). Test `test_adminmanageplugins_refuses_subtypes_of_other_plugin_types`
  [SEC14_plugin_manager_any_subtype].
- 14.7 partly: `importrule.php` checked only `UPLOAD_ERR_NO_FILE` (an oversized upload ended in a 500); `index.php` showed any lang key from
  `statusmsg`. Fix: the upload must be `UPLOAD_ERR_OK` (`importrule.php:49`); only `import_success` is shown (`index.php:102`). Tests
  `test_importrule_reads_only_a_complete_upload`, `test_index_shows_only_the_import_status_message` [SEC14_import_reads_incomplete_upload,
  SEC14_index_shows_any_status_message].
- 14.8 confirmed, no XSS: `activitynewcontent` did not check the module name. Fix: `validation()` (:235) requires a module type name outside
  `UNUSED_TYPES`, `'0'` only for a template. Test `test_validation_refuses_a_modname_that_is_not_a_module_type` [SEC14_newcontent_any_module_name].
- 14.9 report link confirmed, cosmetic: `lib.php` added the report node without the capability. Fix: it asks `viewassistantreport` (`lib.php:62`).
  Test `test_course_navigation_adds_the_report_node_only_with_the_capability` [SEC14_report_node_without_capability]. The `MOODLE_INTERNAL` guard part
  is refuted: see Open.

## Decisions

Behaviour changes an administrator would notice:

- **The availability (ac) condition is for `managecourserule` holders.** Only a user with `managecourserule` in the course, on a site with
  availability on and the `ac` subplugin enabled, sees the availability tab, saves, restores or resumes a non-empty tree
  (`rule::availability_allowed()`). Students and non-editing teachers lose it, and an existing tree whose owner no longer passes the check evaluates
  to false, so that rule stops firing.
- **Calendar events must be the course's.** `calendarstart` and `calendareventto` accept and evaluate only a course event of the course being
  evaluated. A category or site rule naming one course's event fails validation in every other course it is assigned to.
- **A suspended or demoted owner cannot reach others.** A rule whose owner is deleted, suspended or `nologin` runs no action. An action aimed at
  anybody other than the owner (another user, or every user) needs the owner to hold `managecourserule` in the course, the right that decides whose
  triggers a rule gets; a teacher demoted to student keeps only actions aimed at themself. The manager archetype holds `manageallrule` but not
  `managecourserule` by default.
- **Identity placeholders are empty in public sinks.** `{User_Email}`, `{User_Username}`, `{User_Address}`, `{Teacher_Email}` and `{Teacher_Address}`
  are empty in a forum post and in the report row; in a private message they are filled as core would show them to the recipient.
- **Course rules keep their default context.** Assigning a course rule to categories or courses no longer moves its default context to the site;
  templates and site rules keep the site.
- **Templates need `managesiterule`.** Creating or importing a site template, and turning a shared rule into one through `share_rule_all`, require
  `managesiterule` at the site course, besides `createrule` or `shareruleall`.
- **`forummessage` refuses group mode without `accessallgroups`.** In a forum with separate or visible groups, the action posts only when the owner
  holds `moodle/site:accessallgroups` in the forum (core requires it to post to all participants in either mode).

## Open

- ~~The engine never reads a subplugin's enabled flag at run time.~~ Fixed in round 2 (N4).
- **The condition `check_capability()` takes no user.** `notificationconditionplugin::check_capability($context)` asks the session's user;
  `restore_verdict()` passes the restorer's id, which only the action subplugins read. For conditions the restore relies on the session switch below.
- **The restore's `set_user` switch is unproven in a real request.** `decide_restored_rules()` switches the session to the restore's user so that
  conditions decide as them; the PHPUnit test runs in one process. An asynchronous course copy on the mini cluster (cron in a new container) has not
  been run.
- **SEC-14.9's `MOODLE_INTERNAL` guard is refuted and not added.** `lib.php` holds only functions, and the fleet rule is that a file whose only
  top-level constructs are functions or a class omits the guard (the sniff warns, and warnings fail the build).

## Diff read of the fix (2026-12-07)

A read of the fix's diff found three low findings (siblings of SEC-07, SEC-08, SEC-09 and SEC-11) and two informational ones. F1-F3 are fixed; F4 and F5 are not.

### F1 (low) The delete observers of events and groups judge every course's rules

`calendarstart`, `calendareventto` and `usergroupadd` selected every rule's condition by the `cmid` column, paused the rule and mailed its owner the course
name of the event's course when validation failed. The restore wrote the column raw and nothing compared it with the parameters, so a crafted backup (or a
rule saved before SEC-07) could make course B's owner receive course A's name when A's item was deleted.

- **Fix.** The three observers ask `broken_rule::conditions_naming()`: active rules that apply to the event's course (`rules_applying_to_course()`), whose
  column and whose parameters both name the deleted item, one notice per rule. `rule::parameters_well_formed()` (so `restore_verdict()`, the resume and
  `stored_elements_well_formed()`) refuses a condition whose column differs from the `cmid` its parameters carry. Every writer of the column
  (`convert_parameters()` of the 13 conditions that set it) writes the same number in both, and the remap in `update_after_restore()` rewrites both, so the
  comparison made after the remap passes a legitimate restore; a null column is not compared.
- **Tests.** `calendarstart_observer_test::test_deleting_an_event_pauses_only_the_rules_of_its_course_that_name_it`, the same name in
  `calendareventto_observer_test`, `usergroupadd_observer_test::test_deleting_a_group_pauses_only_the_rules_of_its_course_that_name_it` (control: the rule of
  the course naming the item is paused and its owner mailed; a rule of another course naming it by column and parameters, one naming it by column only, and a
  rule of the course whose parameters name something else stay active and mail nobody), and
  `backup_restore_test::test_restore_refuses_a_condition_whose_column_differs_from_its_parameters` (control: the legitimate group rule is restored and remapped;
  the file as written keeps the other rule, paused).
- **Gates.** `SEC_F1_conditions_naming_ignores_course_scope`, `SEC_F1_conditions_naming_ignores_parameters`, `SEC_F1_restore_keeps_column_parameter_mismatch`.

### F2 (low) The assignment checks its right before taking any lock

`rule_assignment::set_assigned_contexts()` ran `require_targets_allowed()` and read the default row before its transaction, so two assigners racing could
re-insert a target the second one had no right over.

- **Fix.** The check, the default-row read and the replacement run under a core lock per rule (`ruleassign_<ruleid>` of the `local_notificationsagent` lock
  type); a caller that cannot have it gets `assignlocked` and writes nothing.
- **Test.** `rule_assignment_test::test_an_assignment_waits_for_the_lock_of_the_rule` (a refusing lock factory through `$CFG->lock_factory`; the rows are
  unchanged; control: the free lock writes). Contention across processes is not proven.
- **Gate.** `SEC_F2_assignment_without_lock`.

### F3 (low) `ac` judges the owner more loosely than the actions

`ac::owner_may_use_availability()` rejected only a missing, deleted or suspended owner; the actions also reject `nologin` and ask an active enrolment when the
right comes only from the course role.

- **Fix.** One rule, `rule::owner_is_live_in_course()`, called by `notificationactionplugin::owner_may_execute()` and by `ac`; each passes the check of its own
  right above the course.
- **Tests.** `ac_test::test_evaluate_refuses_a_nologin_owner` and `ac_test::test_evaluate_refuses_an_owner_whose_enrolment_is_not_active` (the capability is
  asserted true first, with a suspended and with an ended enrolment; the reactivated owner is the control).
- **Gates.** `SEC_F3_ac_skips_owner_liveness`, `SEC_F3_action_skips_owner_liveness`; the existing `SEC09_owner_*`, `R4_owner_enrolment_not_asked` and
  `SEC06_ac_evaluate_suspended_owner` now point at `classes/rule.php`, where the code moved, and the first and the last two also name the `ac` tests.

### F4 (info, not fixed) Restore's template flags use `managesiterule` only

The restore decides a template's flags with `managesiterule`, while `require_create_allowed()` allows a template in the site course only. Admin-only in
practice.

### F5 (info, fixed in round 2 as N2) A clone's `usermessageagent` validation judges the source owner

The clone's validation of the recipient reads the source rule's owner, while the run-time gate (`owner_may_execute()`) refuses by the clone's owner. The clone
can be accepted and then refused at run time.

### F1b (low) The module-deleted observer judges every course's conditions and actions

`local_notificationsagent_observer::course_module_deleted()` selected the conditions by the `cmid` column of any rule (the earlier round scoped only its `ac`
rows) and the actions by a parameter match of any active rule, then paused each rule and mailed its owner the deleted module's course name.

- **Fix.** It asks the rules that apply to the module's course (`broken_rule::rules_applying_to_course()`) first. The conditions come from
  `broken_rule::conditions_naming(null, ...)` (column and parameters both name the module, any subplugin), plus the `ac` conditions of those rules, which name
  modules inside their tree and stay validated as the earlier round left them. The actions are read from those rules only and must name the module in the
  `cmid` parameter. One notice per rule.
- **Test.** `observer_lifecycle_test::test_deleting_an_activity_pauses_only_the_rules_of_its_course_that_name_it`, through core's `cm()->delete()`: the rule of the
  course naming the module is paused and mailed (control); a rule of another course naming it, one with only the column naming it, an action of another course
  naming it and a rule of the course whose parameters name something else stay active and mail nobody. The two earlier tests of the observer still hold.
- **Gates.** `SEC_F1_cm_deleted_drops_condition_candidates`, `SEC_F1_cm_deleted_actions_ignore_course`, `SEC_F1_cm_deleted_ac_ignores_course`; the F1 gates
  `SEC_F1_conditions_naming_ignores_course_scope` and `SEC_F1_conditions_naming_ignores_parameters` redden this test too.

## Round 2: re-audit of the fix (2026-12-07)

A second external audit of `MOODLE_503_STABLE` at 93c0648 (the merge of the fix above), received the same day: five findings, RE-01 to RE-05, each a
residue of a first-round item, and six informative notes, N1 to N6. Each was verified against the source by its own verifier, then fixed on the branch
`fix/external-audit-2-2026-12-07`. Gates are in `mutations/gates.conf` under "Round 2" (tags `RE0x_*`, `N*_*`, `R2F*_*`).

| Id | Finding | Auditor | Verdict | Status |
|---|---|---|---|---|
| RE-01 | Stored DOM XSS in the body of the five rule dialogs, through `{{#str}}` and `JSON.parse()` | high | confirmed (`=` must also be `\u003d`) | fixed |
| RE-02 | The import sanitiser returns at the root when it carries `text` and `format` | medium | confirmed; low (every sink cleans) | fixed |
| RE-03 | The rule report downloads for a lapsed enrolment or a hidden course through `reportbuilder/download.php` | medium | confirmed; the web services were already safe | fixed |
| RE-04 | `usergroupadd` saves any group of the course; its name reaches the card | medium | confirmed; low-medium, no XSS | fixed |
| RE-05 | Calendar conditions list hidden course events | low | refuted as a leak (core never hides a course event); hygiene | fixed, choice only |
| N1 | `custominfo::validation()` reads `$child->id` of an "any group" node | info | confirmed, a warning | fixed |
| N2 | A clone's elements are judged as the source owner's (round 1's F5) | info | partly: a non-editing teacher, not a student | fixed |
| N3 | `itemgraded` saves a grade item its picker hides | info | confirmed, no disclosure | fixed |
| N4 | The engine runs elements of a disabled subplugin (round 1's Open item) | info | confirmed | fixed |
| N5 | "Course members only" e-mail checks the reader alone | info | confirmed; core's rule is `enrol_sharing_course()` | fixed |
| N6 | No size bound on an imported file | info | confirmed | fixed |

### RE-01 (high) The dialogs' question was markup

The delete, share, share-all, unshare-all and status dialogs rendered `{{#str}}key, local_notificationsagent, {"title": "{{rule.title}}"}{{/str}}`. Mustache
escapes `& < > " ' / ` and `=` but not the backslash, so a title such as `\u003cimg src\u003dx onerror\u003dalert(1)\u003e` passes PARAM_TEXT and every
escape; core's string helper (`lib/amd/src/local/templates/renderer.js` and `mustache_string_helper` alike) `JSON.parse()`s the argument, and a
`{{#str}}` result is inserted as HTML. A teacher's shared rule ran script in the administrator's session when they approved or rejected it. `delete` also
carried `{{rule.type}}`, which holds the course short name and the owner's name. A lone backslash in a title broke the dialog's text.

- **Fix.** Each module builds the question with `getString()` (`amd/src/rule/{delete,share,shareall,unshareall,update_status}.js`) and the template prints
  `{{ rule.body }}`; no template hands a variable to a string helper.
- **Tests.** `tests/output/modal_templates_test.php`: `test_no_string_helper_takes_a_variable` reads every template of the plugin and its subplugins by
  glob; `test_modal_prints_question_as_text` renders each dialog with a title holding markup and JSON escapes, the question present and escaped (control)
  and no element made of it.
- **Gates.** `RE01_*_body_unescaped` (a triple stash, one per dialog), `RE01_shareall_str_with_variable` (the old shape).

### RE-02 (medium, low in effect) The import's root could pass for an editor value

`sanitise_import_data()` treated any array with `text` and `format` as an editor value, cleaned those two keys and returned, and it was first called on the
file's root: a root with `"text": "", "format": 1` skipped the title's PARAM_TEXT, the runtime's PARAM_INT and every nested editor's `clean_text()`. The
title is printed through `format_text()` and editor text is cleaned again where it is sent, so no script ran; the stored data broke the round's rule
"cleaned once, at write time".

- **Fix.** An editor value is one below the root whose keys are among `text`, `format`, `itemid`; `import_rule()` cleans the title and the runtime itself,
  where it stores them, a second layer with no gate of its own (it reddens nothing while the sanitiser holds).
- **Test.** `rule_access_test::test_import_cleans_a_root_that_looks_like_an_editor_value`, through `import_rule()`, with the same file without the extra keys
  as its control.
- **Gate.** `RE02_root_taken_for_editor`.

### RE-03 (medium) The report's download page logs in without the course

Core's `reportbuilder/download.php` calls `require_login()` without a course and then the system report's `can_view()`, which asked only the capability and
the "disable user use" switch. A role assignment outlives a suspended or ended enrolment and `has_capability()` ignores course visibility, so a teacher
whose enrolment lapsed downloaded every student's notification history, and a student of a hidden course their own rows. `report.php` and the report's web
services (`validate_context()`) were already safe.

- **Fix.** `rule::viewer_may_enter()`: a hidden course needs `moodle/course:viewhiddencourses`, then `is_viewing()` or an active enrolment (the fleet pattern
  "an active way in as staff", never `can_access_course()`); the site course admits every user, as core's `is_enrolled()` does. `rules::can_view()` asks it
  in a course context, and the import form asks the same predicate (diff read F3).
- **Tests.** `rules_test::test_report_refuses_a_teacher_with_a_suspended_enrolment`, `..._a_student_of_a_hidden_course`,
  `..._a_role_without_enrolment_and_admits_the_administrator` (guest access enabled without a password: `can_access_course()` says yes, the report says
  no), each with its control; `import_form_test::test_check_access_refuses_a_suspended_teacher`.
- **Gates.** `RE03_can_view_skips_way_in`, `RE03_hidden_course_entered`, `RE03_lapsed_role_enters`, `B_import_form_skips_enrolment`.

### RE-04 and N3 (medium, low in effect) A save accepted what the picker hides

`usergroupadd`'s picker lists the user's own groups (all of them with `accessallgroups` or `managecourserule`), filtered by core's group visibility; its
validation accepted any group of the course, and the rule card printed the group's name. The add and remove group actions had the same gap, and
`itemgraded` saved a grade item its picker hides. Validation also runs from the cron and the observers with no user, so the check for the writer cannot
live there.

- **Fix.** A seam beside the validated activity: `notificationplugin::actor_may_choose($courseid, $userid)` (true by default), overridden by the three group
  plugins and `itemgraded`, each sharing one helper with its picker (`groups_offered_to()`, a mirror of `groups_get_all_groups()`' visibility rule for a
  given user; `itemgraded::activities_offered_to()`). `rule::element_valid()` asks it for the writer, so a save, clone, import, resume or restore (as the
  restorer) refuses a choice the picker would not offer. Group names on the card go through `format_string()`. The group actions also ask the owner's group
  scope when they run (diff read F4).
- **Tests.** `element_choice_access_test` (a separate-groups course with groups of visibility all and none, the student's own and another; a hidden grade
  item; a restore decided for a user other than the session's), `test_group_names_on_the_card_go_through_format_string`, and
  `test_execute_action_asks_the_owner_group_scope` in both actions.
- **Gates.** `RE04_*`, `N3_*`, `R2F4_*`; the round-1 picker gates `SEC10_picker_*_all_groups` now point at the shared helper.

### RE-05 (low, refuted as a leak) Hidden course events

The calendar conditions listed and accepted course events with `visible = 0`. Core never writes such an event (only module events are hidden, with their
module), so nothing leaked; the pickers now follow the calendar. The filter applies to choosing an event (the picker and the save's check), not to
evaluating a saved one: there it would make an exception that names a since-hidden event read false and let the rule fire (diff read F1).

- **Tests.** `test_hidden_course_event_is_not_offered` and `test_hidden_saved_event_still_evaluates` in both conditions.
- **Gates.** `RE05_*`, `R2F1_*`.

### Notes N1, N2, N4, N5, N6

- **N1.** `custominfo::validation()` reads `$child->id ?? 0` for group and grouping nodes. Test `ac_test::test_validation_accepts_a_group_node_without_an_id`;
  gate `N1_group_node_without_id_warns`.
- **N2.** A student clones only their own rules (the clone needs `allows(EFFECT_VIEW)`), but a non-editing teacher could clone an editing teacher's rule and
  save a recipient judged as the editing teacher's. `require_manage_allowed()` makes the clone the cloner's once its access check has passed. Test
  `rule_access_test::test_clone_judges_elements_against_the_cloner`; gate `N2_clone_judged_against_source_owner`.
- **N4.** `rule::uses_disabled_subplugin()` reads the rule's stored condition and action rows (and the availability types inside an `ac` tree, diff read
  F2) against the enabled and the installed plugins; the engine skips such a rule whole. Dropping only the element would widen the rule. Triggers that fall
  due while it is disabled are not replayed. Tests in `tests/engine/notificationsagent_engine_test.php`; gates `N4_*`, `R2F2_availability_types_ignored`.
- **N5.** `identity_value()` shows a "course members only" address when `enrol_sharing_course($person, $reader)` holds, as core's profile does. Test
  `rule_access_test::test_identity_placeholders_course_members_address_needs_a_shared_course`; gate `N5_course_members_reader_only`, and the round-1 gate
  `SEC14_identity_course_members_only_open` re-anchored.
- **N6.** `import_form::read_import_file()` refuses a file over `import_form::MAX_BYTES` (1 MB) before reading it, for the modal form and `importrule.php`;
  the file picker carries the same `maxbytes`. Test `rule_access_test::test_import_refuses_a_file_over_the_size_cap`; gate `N6_import_size_uncapped`.

### Diff read of round 2

A `security-diff-read` of the round's diff found no blocking defect. F1 (the hidden-event filter reached evaluation), F2 (N4 missed availability types),
F3 (the import form kept its own "may enter" predicate; core's dynamic form already validates the context, so consistency only) and F4 (the group actions
asked the scope at save time only) are fixed as above; a temporary import file that could not be saved is refused and the file is removed after reading.
Not changed: the availability tree's group nodes are not limited to the picker of core's availability editor (the `ac` condition is for holders of
`managecourserule` only, a decision of round 1); `uses_disabled_subplugin()` costs two indexed queries per rule per cron run; `Notification.addNotification()`
receives only web service warnings without rule text.
`uses_disabled_availability_type()` reads an `ac` tree that does not decode as naming no disabled type; such a tree already fails closed when the
condition is evaluated (round 1, SEC-06), and no test of this round holds that path.

### Still open after round 2

- The condition `check_capability()` takes no user, the restore's `set_user` switch is unproven in a real request, and the assignment lock is unproven under
  real contention (round 1, above).
- RE-03 is tested through `can_view()`, the hook core's download page runs; the download itself has not been run in a browser or on the mini cluster.
- Re-enabling a subplugin queues no trigger rebuild, so a rule whose only trigger fell due while it was disabled waits for its next event.
