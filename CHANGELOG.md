# Changelog

All notable changes to this fork are documented in this file. Upstream's history is in its
commit log (UNIMOODLE/moodle-local_notificationsagent).

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Releases are
named `<upstream release>+uai.<N>`.

## Unreleased

### Added

- Upstream's "5.3 compatibility" (2026-12-10): a student assigned to a course after a generic rule
  fired is scheduled by the conditions activityend, activitymodified, activitynewcontent,
  activityopen, calendareventto, calendarstart, courseend, coursestart and ondates; `itemgraded`
  names a grade item, not only an activity; the action tab of the rule form adds actions like the
  other tabs; every role with the student archetype counts as a student.
- Moodle 5.3 only: `$plugin->supported = [503, 503]` and `$plugin->requires = 2026100500`.
- GitHub CI through the moodle-an-hochschulen reusable workflow, one job for Moodle 5.3.
- Brazilian Portuguese language packs for the plugin and its 30 subplugins.
- `LICENSE` and `COPYING.txt` (GPL v3), release hygiene in `.gitattributes`, the plugins
  directory readiness test.

### Changed

- The rule editor shows each blank of a condition, exception or action title as a badge named
  after the field that fills it ("Time", "Activity") instead of a marker such as `[TTTT]`; the
  field labels lose their marker, and the lists conditions and actions are added from show "…"
  in place of each marker. The "number of times" field of `numberoftimes` is labelled "Number of
  times".
- The badges show the values chosen as the fields are filled ("3 days 1 hour", the activity's
  name), and the field's name again while it is empty; a message, written in an editor, keeps its
  field's name. The badges keep the sentence's case on themes that capitalise badges.
- The late-enrolment scheduling of upstream's 5.3 sync applies to active participants only: a
  student role on a suspended, ended or not yet started enrolment schedules nothing, and neither
  does a suspended account.
- A late student is scheduled from what they were sent, read from the report: a second student
  role, a re-enrolment or a second enrolment method of a student the generic notification already
  reached schedules nothing, and a student is scheduled only for generic notifications that went
  out without them. A student's own trigger of a generic rule stops once the rule reached them
  as many times as it fires, generic notifications included. The nine conditions share one
  scheduler that keeps one late trigger per rule and student, and the trigger cron evaluates a
  rule once per course and user in a run.
- `itemgraded` keeps the hidden-grade rule and the picker's scope with grade items: a stored grade
  item must belong to the course and to the activity the condition names, and must be one the
  picker offers its writer.
- An action now runs only while the rule's owner holds that action's capability in the course,
  so an existing rule whose owner left the course or never held it (a student's rule with a
  forum or message action) records a failed action instead of sending. Review such rules after
  upgrading.
- Deleting a rule erases it with its conditions, actions, assignments and history; it used to
  leave them behind.
- A course restore decides each rule as a save of the rule form does: the restorer owns it
  unless they hold `manageallrule`, it is a plain course rule unless they hold `managesiterule`,
  a rule with an element they may not add is not restored, and one naming a group, forum or user
  the restore did not bring stays paused. A restore that deletes the course's contents detaches
  the course from site templates and other courses' rules instead of deleting them.
- An action runs for an owner who holds its capability only in the course while their enrolment
  there is active; forum actions ask the forum's own permissions.
- A trigger that fails in the cron pauses only a rule assigned to that one course; a template or a
  rule of several courses drops that trigger and keeps running elsewhere.
- A restored rule the backup assigns to no course of the restore is not kept, with its own line in
  the restore log.
- `adminmanageplugins.php` alone decides access to the subplugin manager (`require_admin()` and the
  session key); the manager's duplicate check is gone.

- Who a rule reaches is one question with one answer. A rule started by an event (a visit, a grade, a group) now reaches
  the active students only, as the rules started by a task do: co-teachers, visitors and students whose enrolment ended are
  no longer messaged or added to groups. A learner whose role does not have the student archetype was reached by event
  rules until now and is not any more.
- An availability restriction beside date conditions chooses the students the rule reaches, instead of being evaluated once
  for nobody in particular. A rule with an inclusive restriction ("must belong to group A") went out only to the students who
  met it when the rule was saved; it now goes out to whoever meets it when its date comes.
- A rule a manager made required is changed, paused, deleted or shared only by who may require rules (`forcerule`,
  `manageallrule`, or `managesiterule` on the site course). Its author sees it as before and may copy it; the links on its
  card were disabled and the pages and services behind them were not.
- A teacher edits, or pauses, somebody else's rule that is also assigned to other courses only when they run the rules of
  every one of them (`manageallrule` for a category). A save rewrites the rule in all its courses and makes the editor its
  owner. Such a teacher makes a copy.
- The days of the `ondates` condition are days of the server's calendar, whoever chooses or reads them. A rule saved by
  somebody in another time zone keeps the dates it was stored with: check them once in the editor.
- A rule about the course end is no longer accepted in a course with no end date, where it could never go out. Such a rule
  now shows as broken and cannot be resumed until the course has an end date.
- The owner of a rule paused because its group, grouping or recipient was deleted is told an hour later instead of at once.
- The conditions about dates (`activityend`, `activityopen`, `calendareventto`, `calendarstart`, `courseend`,
  `coursestart`) are looked at every night instead of on day 30 of each month.
- **When a rule goes out is decided at one place, just before it does**, from the course's dates, when each of its conditions
  became true, what it has sent to whom and when it was last saved in that course. It keeps the seven promises listed in the
  README, whoever scheduled it:
  - In a course whose end date has passed nothing goes out, except by what a student does there or a save of the rule in the
    course after the end. Repetitions used to go on after the end, and grades given then were announced.
  - What fell due more than a week ago is not announced, except by a save of the rule in the course: not by an assignment, a
    resume, a nightly task, a stopped cron that runs again, or an availability restriction that admits somebody weeks later.
    "N days before the course ends" is such a date too. Somebody who joins late is told if they joined in the last week.
  - Nobody is sent a rule more often than its number of times or before its interval is over. The interval is exact, and a
    student told late has their own.
  - An edit of a site rule, an assignment, a resume or a nightly task does not write to a course or student the rule had
    finished with, also when the rule is to go out more times than before; a save in the course does.
  - A rule with nothing that tells since when it is due ("department is Law", "on Mondays") needs the course to be under way:
    begun, and with an end date still to come or, with none, no older than the site's course duration; after that it reaches
    a student who joined or opened the course in the last week.
- A student told alone, for joining late, of a rule that goes out several times is not told again by each second enrolment
  method, second role or new enrolment; nor after an upgrade, when the rule's last firing had reached them.
- Who joins a course after a rule went out there is told once, whatever the rule asks: days of the week and restrictions
  included, and also when they joined while the rule was paused or the course hidden. One observer does it instead of nine.
- Who an old submission holds back is asked about daily for a week, and told if it is taken back.
- Who joined late and was held back by an exception is told when it ends, also when it is undone or the rule was saved
  meanwhile. A save in the course reaches whom a course-wide rule had left out there: correcting a typo sends a rule that had
  finished, however old its date, to the current students it had left out.
- Who joins a course before it begins, after a rule with no date had gone out there, is told once when it begins.
- What happens to a student while the course is hidden (a grade, a group, a completion) is told once it is shown, also when the
  rule waits there for somebody else.
- A course-wide rule counts for each student it reaches, not only for the course.
- An edited site rule reaches only whom it was waiting for. Changed conditions are asked within the hour wherever it had
  something scheduled. An edit of the text alone leaves every date as it was.
- The nightly tasks and assignments look at the students of a rule evaluated student by student in every course of a
  category, and schedule those for whom it is still news.
- **Upgrade.** What each rule had sent, read from the report, is counted for each student, and the triggers the scheduled task
  had passed by are dropped. After that the promises above hold: nothing older than a week goes out, on a site whose scheduled
  task had stopped too, and what a rule had begun goes on in the courses that are under way.
- A rule of dates whose availability restriction nobody meets on the day asks again every day for a week, and goes out once
  somebody does.

### Removed

- Upstream's GitHub workflows (Moodle directory release, issue auto-assignment).

### Fixed

- Switching the language on the rule editor no longer fails with "A required parameter (action)
  was missing", and switching it on the report keeps the course and rule: both pages now keep
  their parameters in the page URL the language menu reloads.

- Every action of a course-wide rule runs for everybody it is for. Until now the second action reached one student only, and
  a message to one named student sent every other action to that student alone.
- A message to a named person in a repeating course-wide rule keeps the rule's interval; it was sent every hour, or every
  night.
- A student who enrols late no longer makes a rule post in the forum again or message the teacher again, and is never
  written to more often than the rule fires.
- "N days after the activity opens" waits for an activity that has not opened yet instead of going out within the hour, and
  "N days after the calendar event" is scheduled for an event still to come.
- A rule saved in a hidden course, resumed, restored or assigned to a course or category is scheduled there. An edit of a
  site rule ends nothing: a repetition goes on, and a rule that waited for its day still does, with the new content it
  holds, also when it is edited while paused or while a course is hidden.
- A rule taken off a course or category, or whose course moves out of the category, sends nothing more there; what had been
  scheduled went out all the same. A template sends nothing, whatever it is assigned to.
- A trigger evaluated false leaves the queue. A few thousand of them due at one moment stopped every notification of the
  site, and one could end a repeating rule for a student for good. `numberoftimes` names its next date.
- The nightly tasks look at every course of a rule evaluated student by student; they stopped at the first one.
- A rule edited in its course keeps the new content it was holding, as a site rule does.
- Adding an exception about each student to a repeating rule, or taking it out, keeps its count and its interval; the whole
  class was written to again at once. Taking it out no longer ends the rule for those it had begun for.
- "Except N days after the last session" and "except N days after the first session" no longer keep a rule from every student
  who opens the course: the rule waited for the one moment the exception holds it back.
- A copy of a rule that was offered to the site, or approved for it, is a plain rule of whoever copies it; it was listed as
  offered, and its owner could not withdraw it.
- After a course reset with new dates or a new class, "first session" and "entry in the activity" count from the new term.
- A student who enrols is told of new or changed content only when there is some. A rule with an exception about each student
  told every newcomer that a page had been added when none had.
- A rule that asks only a restriction goes on once a student meets it again.
- A trigger that comes due while its course is hidden or its rule paused goes out when that ends within a week, new content
  included.
- New content told alone to somebody who joined late is still told to the rest of the class, and only once to them.
- `itemgraded` tells the students of a blind-marked assignment when its identities are revealed, however long before that each
  was graded.
- A repetition that waits more than a week for `numberoftimes`, or for the date of an exception ("except 14 days before the
  event"), goes on also in a course with no end date.
- A repeating rule asks each time whether its condition still holds (last access, unanswered thread, group, completion,
  submission) and tells new content once. Leaving a group schedules the rules that name it as an exception.
- A rule assigned to a hidden category no longer stops the event rules of other courses, and a category rule is found
  whatever course ids exist.
- The dates of a course are read from the course, so a reset or a restore is seen at once; a reset that changes them starts
  the course's rules again.
- `{Follow_Link}` in a rule on a group or a calendar event, or on an activity without a page, is the course's address instead
  of an error that paused the rule.
- The private forum reply answers only the threads that waited as long as the rule's "forum without reply" condition says.
- A message to a chosen tutor, non-editing teacher or manager in a rule evaluated student by student is sent for each
  student; it was dropped without a word unless that person could manage the course's rules.
- A rule assigned to a category that names an activity of one course no longer runs in the others.
- Grades hidden until a date count from that date in `itemgraded`, and a grade that will meet the condition is looked at
  again that day.
- "Log in as" a student no longer shows, and so uses up, the student's pop-up notifications, nor counts as their first
  visit to the course or to an activity. A course opened in the Moodle app leaves the pop-ups for the next page the
  student opens on the site.
- A cache purge between a save and its background rebuild no longer leaves the rule with nothing scheduled, and a rebuild
  whose process died no longer holds the rule back for ever.
- Deleting a group pauses only the rules of its course whose actions name it. Deleting a course, or restoring over its
  contents, no longer writes to the owners of rules that go with it, and a rule that runs in another course keeps running.
- A restore of a course over itself, with users, remembers that a rule already went out to the whole course.
- Opening a course updates the schedule of that student only, on indexed columns, and the firing counts are read from the
  database instead of a shared cache two web nodes could overwrite.

Security, from the feature sweep of 2026-12-06 (`docs/security-sweep-2026-12-06.md`, D1-D13):

- Every door that takes a rule (the rule editor, export, import, the nine web services) now loads
  the rule, binds it to its course and checks its owner or `manageallrule`; a missing rule and a
  refused one give the same answer. `action=add` with a rule id no longer edits someone else's
  rule, and `createrule`, `editrule` and `managesessions` are enforced.
- A rule save or import accepts only its own conditions and actions, asks each subplugin's
  capability and checks the pickers' scope (group, forum and recipient of the course); actions
  run only while the rule's owner holds their capability, and the private forum message posts
  as the owner.
- `importrule.php` requires login and the session key; an import sets the owner to the importer
  and decides the template flag itself. Rule titles and user names are escaped in the report.
- "Disable students use" applies to every page, web service and the import.
- Assigning a template asks `assignrule` in every course and category it is added to or
  removed from.
- One failing rule no longer stops the scheduled task for every course: it is paused and its
  owner notified. A delegated transaction is no longer left open by the trigger rebuild.
- A course backup without users carries no firing history or report; restore maps users and
  cleans rule names.
- Privacy: the provider is a plugin provider, finds every row it deletes and erases a rule whole
  (conditions, actions, assignments, triggers, cache) unless another course still uses it.
  Deleting a user, a category or an activity cleans the rows that name it.
- The "item graded" condition ignores grades hidden from the student, and no longer lists a grade
  item whose activity is missing.
- A student no longer reads, in the rule report or its filters, a message a rule sent to somebody else about them. Their
  data export has the row without its text.
- Privacy: the person a "message to a user" action writes to is found, exported and erased. The action is left with nobody
  to write to, and a rule of that one course is paused; the same happens when the account is deleted.
- Resuming a paused rule runs the element checks of a save, as the user resuming it: a rule a
  restore paused, or one using a subplugin since disabled or no longer allowed, stays paused.
- The scheduled task skips the remaining triggers of a rule it paused or dropped earlier in the
  same run, so a failing rule is reported once.
- An import refuses a rule that fires more than once without a runtime, as the form does.
- The rule editor's Conditions, Exceptions and Actions tabs switch again on Moodle 5.3
  (Bootstrap 5 `data-bs-toggle`); the template dialogs, checkboxes and selects use Bootstrap 5
  attributes and classes.
- The "activity student end" condition's first-access lookup never matched on MySQL and MariaDB,
  because the backslashes of the event name were SQL literals. It now passes them as parameters
  through `sql_concat()`.
- Creating a template and the site checks of the rule decisions work on a real site: they
  compared the course id strictly against `SITEID`, which a web request holds as a string. Every
  comparison now casts it, and a scanning test keeps it so.
- The rule form's spacing classes are Bootstrap 5 (`me-*`), which 5.3's Behat deprecation check
  requires.

Security, from the external audit of 2026-12-07 (`docs/security-audit-2026-12-07.md`, SEC-01 to
SEC-14):

- SEC-01: the "forum no reply", "activity last send" and "activity modified" conditions pass their
  times to SQL as integer parameters, and a restore drops a condition whose parameters are not
  well formed, so a crafted backup can no longer reach the cron's SQL.
- SEC-02, SEC-03: the rule list escapes every value it prints, inside attributes too, and the
  course short name; the delete, share and status dialogs set their titles as text; an import no
  longer decodes entities after cleaning.
- SEC-04: cloning a rule inserts its own availability row; a subplugin row of another rule can no
  longer be updated or deleted through a save.
- SEC-05: the rule report answers only in the system or a course context and fails closed
  elsewhere, whatever context the client posts.
- SEC-06: the availability condition, its editor and its evaluation are for holders of
  `managecourserule` only, need the subplugin and `enableavailability` on, and check its groups
  and groupings against the course; malformed availability JSON is refused.
- SEC-07: the calendar conditions list and accept only course events of the rule's course.
- SEC-08: deleting a group or a grouping pauses only rules of that course whose availability
  condition names the deleted object.
- SEC-09: an action runs only while its owner is not suspended or deleted and, when it reaches
  somebody other than the evaluated user, holds `managecourserule`; group actions need
  `moodle/course:managegroups`, the private reply needs the forum's reply capabilities and its
  group, the forum post needs `accessallgroups` in a forum with groups, and messages ask
  `can_send_message()`. The recipient picker shows only the identity fields the viewer may see.
- SEC-10: a subplugin's form fragment is served only when the subplugin is enabled and the user
  holds its capability; the activity, forum, grade item and group pickers, and the checks of a
  save, offer only what the user can see.
- SEC-11: assigning contexts keeps a course rule in its course and de-duplicates them; a template
  needs `managesiterule`, also through "share with all"; editing an element of a disabled
  subplugin is refused; a restore caps the firing counts, pauses a rule without a runtime, asks
  `createrule` and decides as the user running the restore.
- SEC-12: the `startdate` setting accepts only existing tables and fields named as identifiers.
- SEC-13: the category and course tree of the assignment dialog is built only on the site view.
- SEC-14: students are active enrolments, not role id 5; capabilities declare their risks;
  identity placeholders are empty in forum posts, the report and messages to readers who may not
  see them; privacy providers skip non-course contexts; the subplugin manager takes only the two
  subplugin types; the import checks the upload; the report link needs `viewassistantreport`.
- From the review of those fixes:
  - Deleting an activity, a calendar event or a group pauses only the rules of that course whose
    conditions name it, and mails only their owners. A restore refuses a condition whose stored
    id differs from the one in its parameters.
  - Assigning a rule's contexts runs under a lock per rule, and a concurrent change is refused.
  - The availability condition asks the same owner checks as the actions: a `nologin` owner, or
    one whose course enrolment is no longer active, no longer runs it.

Security, from the second external audit of 2026-12-07 (`docs/security-audit-2026-12-07.md`,
"Round 2", RE-01 to RE-05 and notes N1 to N6):

- RE-01: the delete, share and status dialogs print their question as text; a rule title holding
  JSON escapes (`\u003c...`) no longer becomes markup in the administrator's dialog. No template
  hands a variable to a string helper any more, and a scanning test keeps it so.
- RE-02: an import cleans every field whatever keys the file's root carries, and cleans the title
  and the runtime again where it stores them.
- RE-03: the rule report, downloaded through core's report download page, asks the course's
  visibility and an active enrolment (or a viewing role) as the report page does; a teacher whose
  enrolment lapsed no longer downloads it.
- RE-04, N3: a save, clone, import, resume or restore accepts only a group or grade item the
  element's picker offers the user writing it (the "user group add" condition, the add and remove
  group actions, "item graded"); the group actions ask it again for the rule's owner when they run;
  group names on the rule card go through the filters.
- RE-05: the calendar conditions list and accept only visible course events; a saved rule keeps
  evaluating its event as before.
- N1: an availability group condition for "any group" validates without a PHP warning.
- N2: a clone is judged as the cloner's rule, so its actions accept only recipients the cloner may
  choose.
- N4: a rule holding an element of a disabled or removed subplugin (or an availability restriction
  of a disabled type) does not run; its elements are
  kept, and its triggers after the subplugin is enabled again run it (triggers that fell due while it
  was disabled are not replayed).
- N5: an e-mail address shown to "course members only" needs a course the person and the reader
  share, as core decides.
- N6: an import file is refused above 1 MB, before it is read.

Other:

- The subplugins' tests run in CI (`phpunit.xml`), and the gates are clean on Moodle 5.3.
