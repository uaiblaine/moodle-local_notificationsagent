# Moodle Notifications Agent Plugin

## Introduction
The Moodle Notifications Agent plugin enhances communication within Moodle courses by enabling automatic message delivery based on customizable rules. Developed by the [UNIMOODLE consortium](https://unimoodle.gihub.io) of 16 Spanish universities (Valladolid, Complutense de Madrid, País Vasco/EHU, León, Salamanca, Illes Balears, Valencia, Rey Juan Carlos, La Laguna, Zaragoza, Málaga, Córdoba, Extremadura, Vigo, Las Palmas y Burgos). Notifications Agent helps educators keep students informed about important events efficiently.

[<img src="https://unimoodle.github.io/assets/images/unimoodle-primarylogo-rgb-1200x353.png" height="70px"/>](https://unimoodle.github.io)

[Project's web page](https://unimoodle.github.io/moodle-local_notificationsagent/).

## Key Features
- **Automated Notifications**: Set rules to send messages automatically based on various conditions.
- **User-Friendly Interface**: Create and manage notifications through an intuitive UI.
- **Mobile Compatibility**: Fully functional on mobile devices.
- **Extensible**: Supports additional subplugins for extending conditions and actions.
- **Platform-ready**: Create templates and force rules from site-admin settings.
- **Open Source**: Distributed under an open-source license.

## Who Should Use This?
Ideal for educational institutions and organizations utilizing Moodle, seeking to improve timely and relevant communication with students.

## System Requirements
This fork supports Moodle 5.3 only (`$plugin->supported = [503, 503]`). Upstream's own releases
cover older Moodle versions. The plugin depends on no other plugin; it ships its conditions and
actions as subplugins (types `notificationscondition` and `notificationsaction`).

## Data, capabilities and settings

### Tables

The plugin keeps rules, their parts, their evaluation state and a log of what each rule did.
Nothing is deleted on a schedule: rows stay until the rule, the course or the user is deleted,
or until a privacy request erases them.

| Table | What it keeps |
|---|---|
| `notificationsagent_rule` | Each rule and template: name, status, sharing state, the user who created it (`createdby`) and when. |
| `notificationsagent_condition` | The conditions and exceptions of each rule, with their parameters. |
| `notificationsagent_action` | The actions of each rule, with their parameters (message subject and body, group, forum, recipient). The recipient's id is erased when that person asks or their account is deleted; a name typed in the text is not found. |
| `notificationsagent_context` | The courses and categories each rule is assigned to. |
| `notificationsagent_triggers` | When a time-based condition next becomes true, per rule, course and user. |
| `notificationsagent_cache` | When each condition is met, per rule, course and user; the triggers are worked out from it. |
| `notificationsagent_launched` | How many times each rule fired for each user in each course, and when. |
| `notificationsagent_report` | One row per action run: rule, user, course, action and the details sent (message text). A student reads their own rows, except those of messages sent to somebody else about them. |
| `notificationsagent_crseview` | (condition `sessionstart`) The first time each user opened each course. |
| `notificationsagent_cmview` | (condition `activitystudentend`) The first time each user opened each activity. |
| `notificationsagent_bootstrap` | (action `bootstrapnotifications`) Pop-up notifications waiting to be shown to a user in a course, with their text. |

### When a rule goes out

- A rule whose conditions are all about dates or about the course goes out for the whole course at once. An availability
  restriction beside such conditions chooses which students it reaches. Any other rule is evaluated student by student.
- Rules reach the active students of the course: a role of the student archetype in the course, an active enrolment and an
  account that is not suspended. A rule a student wrote for themselves reaches that student.
- A student who enrols after a course-wide rule went out is sent what is addressed to each student. Its forum posts and its
  messages to staff are not repeated.
- A rule waits while its course is hidden or it is paused, and goes out when that ends. What falls due while one of its
  subplugins is disabled is skipped.
- Dates are looked at every night. A rule that reaches a course by assignment, resume, restore or because the course is
  shown is scheduled in the background for dates still to come or at most a week old; saving the rule has no such limit in
  its course. Of a rule with several dates the latest counts.
  Exceptions, days of the week and "on dates" days that have begun are not dates of their own: "two days after the course
  start, except at the weekend" is not sent to a course of last year. Neither is "two days after the course start, except
  who is in group A".
- Nothing is scheduled by itself in a course whose end date has passed. What a student does there, and saving the rule in the
  course, still work. Correct a wrong end date, then save the rule.
- A rule with neither a date nor a condition about each student, such as "department is Law" or "on Mondays", has no age of
  its own. Assigned to a category or to a course, it is scheduled where the course is under way: its end date is
  still to come or, with no end date, it began after the plugin was upgraded and no longer ago than the site's default course
  duration (_Course default settings_). Give a course that stays open for years an end date far ahead, or write the rule in
  the course itself, where only a past end date stops it. An "on dates" rule whose days are still to come reaches every
  course it is assigned to that has not ended.
- A rule with a condition about what each student does, or does not do, is started by that student. Beside such a condition,
  days of the week, dates of the calendar and exceptions start nobody: "has not entered for 7 days, on Mondays", assigned to
  a category, reaches a student of last year's course only after they open it again. A course saved or assigned by itself has
  its students looked at once; a date of the course itself, still to come or of the last week, brings its class too.
- Saving a site rule, or a rule assigned to other courses too, schedules nobody new outside its own course. When a condition,
  an exception or the restriction changed, what the rule was waiting for there, a date or a student, is asked again within
  the hour; an interval between two messages goes on to its end. A rule that has ended or stopped somewhere does not start
  again for the class; it does for a student after their next event. A student the edited rule newly covers is reached after
  their next event or the nightly look at the dates. When an edit takes out what made a rule of dates one evaluated student by
  student, such as an exception, whoever waited waits with the class from then on, and the next message reaches everybody.
- An edit keeps the count and the interval of a rule, also when an exception about each student is added or removed: nobody
  is written to more often than the rule fires. New content the rule was holding for its day is kept while the condition about
  it does not change.
- A student who enrols is told of new or changed content when the class has been told of some, not because they enrolled.
- A rule that an old version had stopped for a student starts again with their next event, an unanswered thread or a submission
  from after the upgrade. A rule about an activity that becomes available starts again when it is saved.
- When nobody meets the availability restriction on the day a rule is due, the rule asks again every day and goes out once
  somebody does. A repeating rule goes on from there.
- A message to a chosen person who is not a student of the course, such as a tutor, is sent for each student a rule is
  evaluated for. A chosen student is written to about themselves only.
- Whether a rule is assigned to the course is asked again when a message is due: once it is taken off a course or category,
  or the course moves to another category, nothing more goes out there. A template assigned to a course or category is only
  offered to its teachers and sends nothing.
- A rule that names an activity runs only in that activity's course, also when it is assigned to a category.
- The days of the "on dates" condition are days of the server's time zone.
- Pop-up notifications are shown on the course page of the site, to the student in person; the Moodle app does not show them.
- When a group, a grouping or the person a rule writes to is deleted, the rule is paused and its owner is told an hour later.
- A course reset that changes the course dates starts the count of every rule of the course again.

### Capabilities

| Capability | What it allows | Granted by default to ("teachers" = editing and non-editing) |
|---|---|---|
| `local/notificationsagent:managesiterule` | Manage rules and templates at site level | administrators only |
| `local/notificationsagent:managecourserule` | Manage the rules of a course | editing teacher |
| `local/notificationsagent:manageownrule` | Manage one's own rules in a course | teachers, student |
| `local/notificationsagent:viewcourserule` | View all the rules of a course | teachers |
| `local/notificationsagent:manageallrule` | Manage every rule, whoever created it | manager |
| `local/notificationsagent:createrule` | Create a rule | manager, teachers, student |
| `local/notificationsagent:editrule` | Edit a rule; somebody else's also asks for the right in every other course it is assigned to | manager, teachers, student |
| `local/notificationsagent:checkrulecontext` | Check the context of a rule | manager, teachers, student |
| `local/notificationsagent:deleterule` | Delete a rule | manager, teachers, student |
| `local/notificationsagent:updaterulestatus` | Pause or resume a rule | manager, teachers, student |
| `local/notificationsagent:exportrule` | Export a rule | manager, teachers |
| `local/notificationsagent:importrule` | Import a rule | manager, teachers |
| `local/notificationsagent:assignrule` | Assign a template to courses and categories | manager |
| `local/notificationsagent:forcerule` | Make a rule required on its courses, and change, pause, delete or share one that is: its author no longer can | manager |
| `local/notificationsagent:updateruleshare` | Ask for a rule to be shared as a template | manager, teachers |
| `local/notificationsagent:shareruleall` | Approve the sharing of a rule | manager |
| `local/notificationsagent:unshareruleall` | Reject the sharing of a rule | manager |
| `local/notificationsagent:viewassistantreport` | View the rule report | manager, editing teacher, student |
| `local/notificationsagent:managesessions` | Save the order of the rule list | manager, editing teacher, student |

Each subplugin adds one capability that decides whether a user may add that condition or action
to a rule: `notificationscondition/<name>:<name>` for the conditions `activityavailable`,
`activitycompleted`, `activityend`, `activitylastsend`, `activitymodified`, `activitynewcontent`,
`activityopen`, `activitysinceend`, `activitystudentend`, `calendareventto`, `calendarstart`,
`courseend`, `coursestart`, `forumnoreply`, `itemgraded`, `numberoftimes`, `ondates`,
`sessionend`, `sessionstart`, `usergroupadd`, `weekdays`, `weekend`, and
`notificationsaction/<name>:<name>` for the actions `addusergroup`, `bootstrapnotifications`,
`forummessage`, `messageagent`, `privateforummessage`, `removeusergroup`, `usermessageagent`.

### Settings

Under _Site administration > Plugins > Local plugins > Notifications agent_:

- `local_notificationsagent/disable_user_use`: hide the plugin from users who do not hold
  `local/notificationsagent:managecourserule`.
- `local_notificationsagent/pauseafterrestore`: pause the rules of a restored course.
- `local_notificationsagent/max_rules_cron`: how many triggers the scheduled task evaluates per run, the oldest first.
- `local_notificationsagent/startdate`: where each activity type keeps its start and end dates
  (`pluginname|tablename|startdate|startend`, one per line).
- `local_notificationsagent/tracelog`: write a trace of rule evaluation to the cron log; leave
  it off on a production site.

The conditions and actions are enabled and disabled on the subplugin management page linked from
the same settings.

## Detailed Documentation
For comprehensive usage instructions, visit the [official documentation](https://unimoodle.github.io/moodle-local_notificationsagent/).

## Contribution Guidelines
Contributions are welcome! Please refer to our contributing guidelines on GitHub for more information.

## Credits
This plugin is developed and maintained by the UNIMOODLE consortium. Special thanks to all contributors who have helped in its development.

Notifications Agent was designed by [UNIMOODLE Universities Group](https://unimoodle.github.io/) 

<img src="https://unimoodle.github.io/assets/images/unis-todas-3034x508.png" height="120px" />

Notifications Agent was implemented by Moodle's Partner [ISYC](https://isyc.com/)

<img src="https://unimoodle.github.io/assets/images/logo-isyc-1.png" height="70px" />

This project was funded by the European Union Next Generation Program.

<img src="https://unimoodle.github.io/assets/images/unidigital-footer2024-1466x187.png" height="70px" />

## License
This project is licensed under the GNU General Public License. Please see the LICENSE file for details.

2023 UNIMOODLE

This program is free software: you can redistribute it and/or modify it under
the terms of the GNU General Public License as published by the Free Software
Foundation, either version 3 of the License, or (at your option) any later
version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY
WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
PARTICULAR PURPOSE.  See the GNU General Public License for more details.

You should have received a copy of the GNU General Public License along with
this program.  If not, see <https://www.gnu.org/licenses/>.

## Installation Guide
1. Download the plugin from the [GitHub repository](https://github.com/unimoodle/moodle-local_notificationsagent).
2. Unzip the plugin files into the `/local` directory of your Moodle installation.
3. Complete the installation process via the Moodle admin interface.

## Installing via uploaded ZIP file ##

1. Log in to your Moodle site as an admin and go to _Site administration >
   Plugins > Install plugins_.
2. Upload the ZIP file with the plugin code. You should only be prompted to add
   extra details if your plugin type is not automatically detected.
3. Check the plugin validation report and finish the installation.


## Plugin testing

### PHPUNIT

On your Moodle installation run the command to setup the enviroment:
```sh
php admin/tool/phpunit/cli/init.php
```

This command will run all the test in the plug-in and subplugin suites.
```sh
vendor/bin/phpunit --group notificationsagent
```

If we only need to test one of the suites:
```sh
vendor/bin/phpunit --testsuite local_notificationsagent_testsuite
```

Or one particular test:
```sh
vendor/bin/phpunit local/notificationsagent/condition/weekend/tests/weekend_test.php
```

For further information, visit:

- <https://moodledev.io/general/development/tools/phpunit>
- <https://docs.phpunit.de/>

### PHPDOC
Generate Phpdoc documentation. Run this command on plugin directory.
```sh
docker run -ti -u $UID:$UID --rm -v $(pwd):/data phpdoc/phpdoc -t phpdoc
```
