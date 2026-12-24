# Claude instructions for `local_notificationsagent`

This file is auto-loaded as context whenever Claude works in this plugin's
directory tree. **Fleet-wide standards live in `~/dev/CLAUDE.md`** (coding
style, CI gates, lang-string rules, the `mdl` environment, git rules) — do not
repeat them here. This file keeps only what is true for this plugin, as rules
with a one-line reason each; keep it under ~250 lines, because every session
and every subagent pays for it on every cache write. Measurements, incidents
and the long version of a gotcha go to `docs/` (export-ignored) with a pointer
from the rule.

Plugin context: a Moodle **local** plugin ("Notifications agent") that runs rules a teacher, a
student or an administrator builds out of condition and exception subplugins
(`notificationscondition`, 23 under `condition/`) and action subplugins (`notificationsaction`,
7 under `action/`): send a message, post in a forum, add a user to a group, show a pop-up.
Rules live in a course or as site templates assigned to courses and categories. It owns 8 tables
(rules, conditions, actions, contexts, triggers, evaluation cache, firing counts, report) and its
subplugins 3 more (`crseview`, `cmview`, `bootstrap`); every one is listed in the README. No
dependency on other plugins. Supports Moodle **5.3 only** (`$plugin->requires = 2026100500`,
`$plugin->supported = [503, 503]`). CI is the moodle-an-hochschulen reusable workflow (through
`uaiblaine/moodle-workflows`), one job, `ci-503`, in `.github/workflows/ci.yml` — **update it
when `supported` changes**. Development happens on m503; this repo is
mounted into m503, m503b and the mini cluster at `local/notificationsagent` (see
`~/dev/moodle-dev/plugins.conf`).

This is a **fork** of `UNIMOODLE/moodle-local_notificationsagent` (remote `upstream`, branch
`main`; upstream also keeps `MOODLE_401_STABLE` and `MOODLE_404_STABLE`). Here `main` =
`MOODLE_503_STABLE`. Sync with `git merge upstream/main` in a worktree
(`~/dev/wt-notificationsagent-<topic>`), keeping our `version.php` range and numbers, our
`.github/workflows/ci.yml`, `.gitignore`'s tracked `phpunit.xml` and the fork's fixes; delete
upstream's `.github/workflows/autoassign_issue.yml` and `moodle_release.yml` again if a merge
brings them back (the release workflow would publish to moodle.org under upstream's name).
Keep the diff upstream-friendly: fix defects where they live, leave upstream's structure, names
and comments alone unless a comment is wrong or fails a gate (fork-mode comment audit). Releases
are named `<upstream release>+uai.<N>`; `$plugin->version` is date-based and above upstream's.
The plugin is not on the CAMP registry (forks never are).

## Agent orchestration budget (fleet rule, repeated here on purpose)

Section 6 of `~/dev/CLAUDE.md` (`moodle-dev/CLAUDE.fleet.md`) is the authority and says why.
This short copy reaches sessions that do not load that file: cloud sessions and checkouts
outside `~/dev`. Every subagent gets the model and effort of its role from its agent
definition, and none runs on the session model.

| Role | model | effort | agent |
|---|---|---|---|
| Mechanical sweeps, greps, renames, counts, log reading | `haiku` | `medium` | `fleet-sweeper` |
| Checklists against evidence (handoff counts, spec lines against a sweep log, lang lockstep) | `haiku` | `high` | `fleet-checker` |
| Readers, measurers, graders | `sonnet` | `medium` | `fleet-reader` |
| Refuters and verifiers of a blocking finding | `sonnet` | `high` | `fleet-verifier` |
| Well-scoped implementation (established cause, settled design, written recipe) | `sonnet` | `medium` | `fleet-fixer` |
| Non-trivial implementation (open design, several files, long tasks) | `opus` | `medium`, `high` for tier 3 | `fleet-implementer` |
| Consolidators, critics, estimators, ADR and documentation drafters | `opus` | `medium` | `fleet-synthesist` |

- Launch the `Agent` tool with `subagent_type: "fleet-*"`; the definition carries the role's
  model and effort (`mdl claude-setup` installs them). Where they are not installed, pass
  `model` and `effort`. Aliases only; never `fable`; raise an implementer to `high` for a tier-3
  change (SQL, upgrade steps, privacy, web services, authentication, capabilities, file serving),
  to `xhigh` only for a long-horizon task whose prompt says why; never `xhigh`/`max` on Sonnet or
  Haiku.
- No long command inside a subagent: `mdl ci --matrix`, `mdl mutate` and Behat run from the
  main session in a background Bash command; a subagent runs the fast gate its prompt names and
  reports the command with its counts.
- Workflows only on the user's opt-in, every `agent()` with `agentType: 'fleet-*'`, under 10
  agents. Advisor off by default.
- Check once, in proportion: the tests of what you changed once, the tier's gate once on the
  final head, no benchmark or re-run of a passing test unless asked. Checks a rule requires
  (refusal tests, mutation sweep) stay, and a tier-3 change or a bug that is hard to reproduce
  gets as much checking as it needs.
- Do what was asked; list other work worth doing at the end and leave it alone. The same defect
  at a sibling is part of the fix.
- Think independently: another agent's finding or objection is a claim to check against the
  source, not an order, and only the owner authorises a commit, a push or a merge.

## Commands

```sh
mdl ci moodle-local_notificationsagent --matrix --behat      # tier-3 gate (5.3 x PHP x DB)
mdl ci moodle-local_notificationsagent --branch MOODLE_503_STABLE --php 8.4 --only phpcs,phpdoc
docker exec -w /var/www/html m503-webserver-1 php vendor/bin/phpunit -c public/local/notificationsagent/phpunit.xml
                                                             # plugin + every subplugin suite (mdl phpunit runs none)
mdl behat m503b @local_notificationsagent                    # Behat smoke tests
mdl grunt m503 local/notificationsagent                      # rebuild amd/build (commit with src)
mdl purge m503                                               # after PHP changes that affect output
```

In a Claude Code cloud session none of `mdl`, the stacks or `~/dev/CLAUDE.md` exist. The cloud
environment's setup script (`moodle-dev/cloud/setup.sh`) installs `moodle-plugin-ci` and the `mpci`
runner instead: `mpci` runs every gate on the highest branch in `ci.yml`, `mpci --branch <branch>`
another one, `mpci --reuse --only phpunit --filter <test>` iterates. It cannot run Behat, PHP 8.4 or
MariaDB, so the owner runs the gate the change's tier asks (fleet `CLAUDE.md` section 4; the
matrix for a tier-3 change) before merging: push a branch, open the pull request, leave the merge
to them. If `which mpci` prints nothing, the session was resumed on a container that skipped the
setup script: attach `moodle-dev` and run `bash cloud/setup.sh` from it. See
`moodle-dev/cloud/README.md`.

## Code layout

```
index.php, editrule.php, assign.php,   entry scripts: rule list, rule editor, template assignment,
report.php, exportrule.php,            report, JSON export and import (importrule.php is the old
importrule.php, adminmanageplugins.php  door; classes/form/import_form.php the modal one)
classes/rule.php                       the rule: load, permission, save_form_*, delete, share
classes/notificationsagent.php         static helpers: triggers, cache, rule lists per course/user
classes/engine/                        evaluates a rule for a course and user, runs its actions
classes/notificationplugin.php         base of every subplugin (+ condition/action/ac bases)
classes/external/                      the 9 web services (db/services.php)
classes/task/                          hourly trigger cron, adhoc trigger rebuild, adhoc scheduling of rules that
                                       came to a course without a save there, adhoc notice of a paused rule
classes/observer.php, db/events.php    events that re-evaluate rules
classes/reportbuilder/                 the system report behind report.php
classes/privacy/provider.php           privacy for the 8 own tables
condition/<name>/, action/<name>/      subplugins, each with classes/, db/access.php, lang/, tests/
backup/moodle2/                        course backup and restore of rules
yui/src/form/                          the rule form's YUI module (upstream code)
```

## Architecture gotchas

- **moodle-plugin-ci runs only the parent's PHPUnit suite.** The subplugins' tests run because
  the root `phpunit.xml` lists one suite per subplugin, which is why `.gitignore` tracks it.
  Run it with `-c` (Commands): `mdl phpunit <stack> local/notificationsagent` passes the
  directory without the config and runs no test.
- **The tables keep upstream's names, `notificationsagent_*`** (renaming would touch ~600
  references and every sync). moodle-plugin-ci's `validate` wants `local_notificationsagent*`, so
  the `ci-503` job sets the fork's `validate-skip-table-prefix: true` (owner, 2026-12-06): validate
  passes only when the table prefix is the one requirement it reports missing. `mdl ci` reads the
  same input.
- **`db/subplugins.json` declares `subplugintypes` and `plugintypes`.** 5.0+ reads the first
  (MDL-83705); without it every test touching the subplugins fails with the fallback notice.
- **A subplugin's capability decides who may add it to a rule.** `check_capability()` of each
  subplugin is the rule; a door that saves, imports or runs conditions and actions must ask it,
  not only the form that lists them (`docs/security-sweep-2026-12-06.md`).
- **A rule's owner is `createdby`; the course capability is not ownership.** Students hold
  `deleterule`, `updaterulestatus`, `createrule` and `editrule` by default for their own rules,
  so every door that takes a rule id checks the rule's course and its owner or `manageallrule`.
  A required rule (`forced = 0`) is not its owner's to change, and managing somebody else's rule is asked in every course it
  is assigned to (`rule::may_manage_elsewhere()`), because a save rewrites it everywhere and changes its owner.
- **The report row's user is who the rule was evaluated for; the recipient is in its JSON** (`local\recipient`). Every reader
  of the row (report, export) asks `recipient::sql_is_another()`; a new action that names a person stores it under `UI_USER`.
- **A trigger is a wake-up call, never a verdict.** `notificationsagent_cache` and `notificationsagent_triggers` say when to
  look; `evaluate()` of each condition reads the live fact, since a cached answer outlived it (a student who came back was
  told every day they had been away). Nor is one still to come proof that something waits: the nightly tasks date it again
  for the next of the rule's days, so the upgrade asks the rule's own dates (`db/upgradelib.php`). Only
  `activitynewcontent` and `activitymodified` decide from their cache row, the one record of the event, and only while it
  is newer than the last firing (`is_untold()`).
- **The trigger's user is the subject of the whole run**: evaluated, counted and re-scheduled under that id
  (`GENERIC_USERID` for a rule of dates). Whom an action writes to is decided per action in the engine's `recipients()` and
  never moves the count.
- **Every trigger the cron reads leaves the due set** (deleted or dated later): the queue has no lower bound, so a row left due
  would be read every hour ahead of the others. A hidden course and a paused rule are left out by the query and stay due.
- **Whether a rule is for a course is asked when it is due, not when a trigger is written.** `rule::runs_in_course()` (a rule,
  not a template; assigned to the course or a category of its path) is the one answer, asked by the engine before anything
  else, so no door that assigns, moves or forgets has to clean up. The pause and the course's visibility are not part of it:
  the query leaves those triggers waiting.
- **`rebuildstate` may vanish at any moment.** Only a higher token cancels a rebuild; a missing one never does.
- **`cmid` is a group or a calendar event in three conditions.** Ask `get_activity_cmid()`, or
  `names_activity_of_another_course()`, never the parameter.
- **A group is also deleted by a course deletion and by a restore over the course**, and the rules go after it: its
  observers use `broken_rule::pause_and_notify_later()`.
- **A save schedules nobody new outside its own course; it wakes what waits** (`rule::wake_triggers()`: due now, for the
  engine to ask), and only when an element changed (`has_changed()`): thousands due at once hold the queue. A trigger is one
  user's, and tells nothing about the course or the class: read as "the rule is under way here", one visit wrote to a class of
  last year. A row with `ruleoff` (interval, end, stop) is left.
- **A cache row belongs to the parameters it was worked out from**: an edit that changes them drops it
  (`insert_update_delete()`), one that does not keeps the news a rule holds, in its own course too: no save or rebuild deletes
  or estimates the rows of a condition that `is_known_by_event_only()`.
- **An edit may turn a rule of the course into one about each student, or back.** The count, the interval and the news were
  recorded under the other user: ask `rule::count_firings()`, `rule::get_last_fired()` and `get_recorded()`, never the
  `launched` or cache row of the evaluated user. A save deletes elements first, so the dates that stay are scheduled.
- **What a student does wakes a rule about them; nothing else does** (`rule::is_about_each_student()`, the one answer for
  `schedule_rules_task` and `is_missed_moment()`). A category holds years of courses, so in a catch-up a day of the week, a date
  of the calendar (`is_same_in_every_course()`), an exception or a restriction schedules no class there; only a course's own date
  does. A new condition about each student needs an observer or a task of its own, or `is_woken_by_nothing()`.
- **A `ruleoff` with no date is a stop from before the upgrade.** News of that student ends it, from after the stop and the
  upgrade: an event, or what a task found where the condition can date it (`get_news_moment()`). `activityavailable` cannot.
- **A catch-up schedules nobody in a course that is over** (`is_missed_moment()`, first line: a past end date). A rule with no
  date and no condition about each student has only the course to go by (`is_course_over()`, and a start since the upgrade when
  there is no end date), except in the course it was written in. Every task that schedules, `ac_crontask` too, is a catch-up.
- **An edit that makes a rule the whole course's gives the course one trigger for those of its students**
  (`hand_triggers_to_courses()`): the engine takes a student's trigger of such a rule for a latecomer's. Not from a rule about
  each student, nor in a course that is over: there one student would bring the class.
- **Joining a course is no news of its content**: a newcomer gets the record of the class (`copy_recorded_event()`), or none.
- **A catch-up is not a save.** Tasks and rebuilds nobody asked for in the editor (`set_catchup(true)`) announce no date older
  than a week or than the upgrade (`catchupsince`); a new door that schedules rules goes through `schedule_rules_task`. The age
  is the whole rule's (`is_missed_moment()`), whichever condition or exception is scheduled: any of them brings the rule to be
  evaluated. An exception or a restriction about each student is judged by the dates too; a condition about each student is asked
  no age. So an element that keeps a rule from firing must name its next date, be woken by an observer, or be asked again a day later
  (`rule::reschedule()`, `is_seen_by_task_only()`): a task will not bring an old date back. A condition only an event can date (`is_known_by_event_only()`) is left as it is.

## Testing notes

- Whole rules over several cron runs are in `tests/rule_run_test.php`, the doors that schedule a rule and the upgrade in
  `tests/rule_schedule_test.php`. Core stamps events and checks enrolment dates with the machine's time, not the clock's.
- Tests freeze time through core's clock (`notificationsagent::now()`, `get_clock()`), so use
  `mock_clock_with_frozen()` rather than `time()` arithmetic.
- The security sweep's findings and their status are in `docs/security-sweep-2026-12-06.md`.

## When in doubt

Follow the patterns in existing files. The codebase is internally
consistent — if a new file feels like it matches no existing shape,
re-examine the approach.
