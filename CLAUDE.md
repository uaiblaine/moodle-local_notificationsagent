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
classes/engine/                        evaluates a rule for a course and user, runs its actions; gate.php says whether
                                       it comes too late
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
- **Seven promises, in this order; the earlier one wins** (README, "When a rule goes out"; a reader of a change judges by them):
  1. *Who*: active students of a course the rule runs in at that moment, admitted by its restriction and exceptions, and the
     people an action names, told about such a student. 2. *Over*: nothing in a course past its end date, except by what the
  student does there or a save in that course. 3. *Old*: nothing that fell due over a week ago, except by a save in that
  course. 4. *Often*: never more than its number of times nor within its interval. 5. *Quiet*: what is done elsewhere, the
  nights and an upgrade never write to whom the rule had finished with, nor to the class of a course not under way. 6. *Kept*:
  what waits and is still right goes out; who joins late is told once. 7. *Upgraded*: what reached people goes on. In doubt
  between silence and a message to people it may not be for: silence, and the README says that a save in the course sends it.
- **`engine\gate` is the one place that asks 2, 3 and 5**, just before the engine evaluates, from facts: course dates, when each
  condition became true (`get_moment()`), what was sent (`rule::get_history()`), the last save there (`get_time_saved()`). A
  trigger is a wake-up call, never a verdict: whoever writes one may be wrong. Never add an age, a mark or a "catch-up" case to
  a writer. `generate_cache_triggers()` asks the gate for a whole class only to write no trigger it would drop.
- **A new condition says what it `tells()` and since when (`get_moment()`)**: null for what has not come about, 0 for a time nobody
  recorded. A date, content, an act of the student or a fact by others about them; one that tells nothing (days of the
  calendar, a count) only chooses when. An act is what still counts after a course's end. It needs an observer or a task to
  wake it. A moment is when it reached the student: where core keeps another (a grade marked blind), the event's own cache row
  has it, and `estimate_next_time()` returns that moment, not now, so no later look makes it news again.
- **Content is told student by student, also by a firing for the course**: `get_audience()` leaves out who was told since it was
  added. "Told" for the class is its own row, or everybody's; never somebody's.
- **`gate` asks the other elements about the days gone by** (`waited_for_its_days()`), with `set_timeaccess()`: a condition that
  tells nothing, and an exception about a date, must answer from the context's time.
- **The history is per person** (`notificationsagent_launched`): a firing for the whole course writes a row for the course (-1)
  and one for each student reached, so an edit that turns a course's rule into each student's, or back, needs nothing. User 0
  keeps when the rule was last saved in the course (`rule::SAVED_USERID`, no firings; not in backups). Read it through
  `get_history()`; what another count would say (the report) is only for `record_save()` and the upgrade.
- **More times, set elsewhere, are not for whom the rule had finished with**: `rule::update()` lifts their count with it, and a
  save in their course counts again from the report.
- **A student's own trigger of a course-wide rule** is a latecomer's (`rule::owes()`: it went out for the course without them, and
  after they were last told; never by the counts alone), that of somebody it had begun for before an edit, or else the course's:
  the engine then runs it for everybody. A course firing leaves out who may not be written to yet: they are told when their own
  interval ends, and when that is everybody the course waits with them.
- **Every trigger the cron reads leaves the due set** (deleted or dated later): the queue has no lower bound, so a row left due
  would be read every hour ahead of the others. A hidden course and a paused rule are left out by the query and stay due.
- **Whether a rule is for a course is asked when it is due, not when a trigger is written.** `rule::runs_in_course()` (a rule,
  not a template; assigned to the course or a category of its path) is the one answer, asked by the engine before anything
  else, so no door that assigns, moves or forgets has to clean up.
- **Newcomers are one observer's** (`local_notificationsagent_observer::role_assigned`), whatever the rule asks and also while it
  is paused or the course hidden. An upstream sync that brings back a `role_assigned` in a condition is dropped.
- **`rebuildstate` may vanish at any moment.** Only a higher token cancels a rebuild; a missing one never does.
- **`cmid` is a group or a calendar event in three conditions.** Ask `get_activity_cmid()`, or
  `names_activity_of_another_course()`, never the parameter.
- **A group is also deleted by a course deletion and by a restore over the course**, and the rules go after it: its
  observers use `broken_rule::pause_and_notify_later()`.
- **A save wakes what waits elsewhere, and schedules only its own course** (`rule::wake_triggers()`), and only when an element
  changed (`has_changed()`): thousands due at once hold the queue. A row with `ruleoff` waits out an interval and is left.
- **A cache row belongs to the parameters it was worked out from**: an edit that changes them drops it. The rows of a condition
  that tells of content are the one record of the event: no save or rebuild deletes or estimates them.
- **An exception names no date for the moment it becomes true**: triggers are due at the latest of a rule's dates, so the rule
  would wait for the one moment it is held back.

## Testing notes

- `tests/timeline_test.php` lives timelines drawn at random through the plugin's doors, and `tests/classes/timeline.php` judges
  every message by the seven promises alone, never by the code. After a change to scheduling, sending, saving or the upgrade
  run thousands: `NOTIFICATIONSAGENT_TIMELINES=2000 NOTIFICATIONSAGENT_SEED=5000`, in the environment of PHPUnit. A broken one is
  printed cut down to what matters: make it a case of `found()`. Change the judge only when the README changes.
- Whole rules over several cron runs are in `tests/rule_run_test.php`, the doors that schedule a rule and the upgrade in
  `tests/rule_schedule_test.php`. Core stamps events and checks enrolment dates with the machine's time, not the clock's.
- Tests freeze time through core's clock (`notificationsagent::now()`, `get_clock()`), so use
  `mock_clock_with_frozen()` rather than `time()` arithmetic.
- The security sweep's findings and their status are in `docs/security-sweep-2026-12-06.md`.

## When in doubt

Follow the patterns in existing files. The codebase is internally
consistent — if a new file feels like it matches no existing shape,
re-examine the approach.
