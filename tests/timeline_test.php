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

/**
 * The plugin's seven promises, held over weeks of courses, students, edits and cron runs drawn at random.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use local_notificationsagent\external\update_rule_status;
use local_notificationsagent\form\editrule_form;
use local_notificationsagent\helper\rule_assignment;
use local_notificationsagent\task\notificationsagent_trigger_cron;
use local_notificationsagent\tests\timeline;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Lives each {@see timeline} through the plugin's own doors, and lets it judge every message.
 *
 * The run draws a few fixed seeds. To look further, name how many and the first one:
 * NOTIFICATIONSAGENT_TIMELINES=2000 NOTIFICATIONSAGENT_SEED=1. A timeline that breaks a promise is cut down to the
 * operations that matter and printed; it becomes a case of {@see self::found()}.
 */
#[CoversNothing]
#[Group('notificationsagent')]
final class timeline_test extends \advanced_testcase {
    /** @var int Hour 0 of every timeline: Monday 01/01/2024 00:00 UTC */
    private const EPOCH = 1704067200;
    /** @var string Whoever is of the department of Law */
    private const LAW = '{"op":"&","c":[{"op":"&","c":[{"type":"profile","sf":"department","op":"isequalto","v":"Law"}],'
        . '"show":true}],"showc":[true]}';

    /** @var \core\clock The clock of the timeline */
    private \core\clock $clock;
    /** @var \phpunit_message_sink The messages */
    private \phpunit_message_sink $sink;
    /** @var timeline What should happen */
    private timeline $timeline;
    /** @var int A second role of a student */
    private int $secondrole;
    /** @var array Ids by what they are of and its number in the timeline */
    private array $ids = [];
    /** @var int Messages of every timeline of the test */
    private int $messages = 0;

    /**
     * An administrator, a frozen clock and nobody's messages.
     *
     * @return void
     */
    protected function setUp(): void {
        global $CFG;

        parent::setUp();
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/group/lib.php');
        require_once($CFG->libdir . '/completionlib.php');
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $this->setTimezone('UTC', 'UTC');
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        $this->secondrole = $this->getDataGenerator()->create_role(['shortname' => 'studentcopy', 'archetype' => 'student']);
        notificationsagent::reset_student_role_ids_cache();
        $this->clock = $this->mock_clock_with_frozen(self::EPOCH);
        $this->sink = $this->redirectMessages();
    }

    /**
     * The seeds to draw, a few at a time: a long transaction makes the database slow.
     *
     * @return array Each: the first seed and how many
     */
    public static function seeds(): array {
        $many = (int) (getenv('NOTIFICATIONSAGENT_TIMELINES') ?: 24);
        $first = (int) (getenv('NOTIFICATIONSAGENT_SEED') ?: 1);
        $batches = [];
        for ($seed = $first; $seed < $first + $many; $seed += 12) {
            $batches["from {$seed}"] = [$seed, min(12, $first + $many - $seed)];
        }

        return $batches;
    }

    /**
     * No promise is broken in timelines drawn at random.
     *
     * @param int $first The first seed
     * @param int $many How many
     * @return void
     */
    #[DataProvider('seeds')]
    public function test_the_promises_hold(int $first, int $many): void {
        $found = [];
        for ($seed = $first; $seed < $first + $many; $seed++) {
            $spec = timeline::draw($seed);
            foreach (array_keys($this->live($spec)) as $broken) {
                $kind = preg_replace('/ of .*/', '', $broken);
                $found[$kind][] = "{$broken} (seed {$seed})"
                    . (isset($found[$kind]) ? '' : ': ' . json_encode($this->shrink($spec, $kind)));
            }
        }
        if (getenv('NOTIFICATIONSAGENT_TIMELINES')) {
            $counts = json_encode(array_map('count', $found));
            fwrite(STDERR, "\n{$many} timelines from {$first}, {$this->messages} messages, broken: {$counts}\n");
        }
        $this->assertGreaterThan(0, $this->messages);
        $this->assertSame([], $found);
    }

    /**
     * Timelines that broke a promise once, cut down to what it took, and whom each writes to now.
     *
     * Hours are counted from the first Monday; a course is its start, end and category, a student their enrolment and last visit.
     *
     * @return array
     */
    public static function found(): array {
        $years = -8900;
        $restricted = ['conditions' => [], 'law' => true];

        return [
            'a repetition stops with its course' => [
                self::spec([[-685, 264]], [[-733, -569]], $restricted + ['times' => 4, 'every' => 4], [[54, 'create', 0]]),
                [[54, 150, 246]],
            ],
            'an assignment leaves a class of years ago alone, and not who comes back' => [
                self::spec([[$years, null]], [[$years, -3339], [$years, -3339]], [
                    'conditions' => [['away', 3]], 'courses' => [0],
                ], [[5, 'create', 0], [100, 'visit', 0, 1]]),
                [1 => [172]],
            ],
            'what nobody was told for a stopped cron is not told after a week' => [
                self::spec([[-238, null]], [[-286, -78]], ['conditions' => [['news']], 'times' => 2], [
                    [1, 'create', 0], [300, 'stop'], [315, 'news', 0], [500, 'start'], [520, 'news', 0],
                ]),
                [[520]],
            ],
            'an edit that makes a rule the course\'s shortens nobody\'s interval' => [
                self::spec([[-93, null]], [[-93, -90]], ['conditions' => [['away', 3]], 'times' => 3, 'every' => 6], [
                    [1, 'create', 0], [90, 'enrol', 0, 1], [100, 'save', 0, 'site', ['swap', ['weekdays', range(0, 6)]]],
                ]),
                [[1, 264, 408], [120, 264, 408]],
            ],
            'a rule set to go out more often elsewhere does not write again to whom it had finished with' => [
                self::spec([[-96, null], [-96, null]], [[-96, -90]], $restricted, [
                    [22, 'create', 0], [200, 'save', 0, 1, ['times', 2]], [400, 'save', 0, 0, ['text']],
                ]),
                [[22, 400]],
            ],
            'a restriction with an exception beside it is looked at every day' => [
                self::spec([[24, null]], [[-48, null], [-48, null]], $restricted + ['exceptions' => [['away', 7]]], [
                    [7, 'create', 0], [60, 'visit', 0, 1], [240, 'visit', 0, 0],
                ]),
                [[24], [24]],
            ],
            'a rule saved in a course that is over is not for who joins it later' => [
                self::spec([[$years, -2017]], [[$years, -3000], [$years, -40]], [
                    'home' => 0, 'cats' => [], 'conditions' => [['weekdays', range(0, 6)]], 'exceptions' => [['away', 7]],
                ], [[28, 'create', 0], [249, 'enrol', 0, 2]]),
                [1 => [28]],
            ],
            'days that come round wake nobody in a course that is over' => [
                self::spec([[$years, -695]], [[$years, -6067], [$years, -6067]], [
                    'conditions' => [['away', 2], ['dates', 1, 7]],
                ], [[1, 'create', 0], [30, 'visit', 0, 1]]),
                [1 => [78]],
            ],
            'content told student by student is no news for the class' => [
                self::spec([[-428, null]], [[-476, -286]], [
                    'conditions' => [['away', 3], ['news']], 'times' => 2, 'every' => 4,
                ], [
                    [1, 'create', 0], [5, 'news', 0], [120, 'save', 0, 0, ['swap', ['weekdays', range(0, 6)]]],
                    [130, 'news', 0],
                ]),
                [[5, 130]],
            ],
            'who joins late and is told of new content leaves it untold to nobody else' => [
                self::spec([[-300, null]], [[-300, -290]], ['conditions' => [['news']], 'times' => 5, 'every' => 7], [
                    [1, 'create', 0], [20, 'news', 0], [44, 'news', 0], [68, 'enrol', 0, 1],
                ]),
                [[20, 188], [68]],
            ],
            'who joins late is told of new content once, however late the class is told' => [
                self::spec([[-300, null]], [[-300, -290]], ['conditions' => [['news']], 'times' => 5, 'every' => 3], [
                    [1, 'create', 0], [20, 'news', 0], [44, 'news', 0], [68, 'enrol', 0, 1], [80, 'stop'], [160, 'start'],
                ]),
                [[20, 160], [68]],
            ],
            'a grade counts from when the student got it, not from when it was given' => [
                self::spec([[-300, 600]], [[-300, -290], [-300, -290]], [
                    'home' => 0, 'cats' => [], 'conditions' => [['graded']],
                ], [[1, 'create', 0], [280, 'graded', 0, 0, 264], [280, 'graded', 0, 1, 24]]),
                [[280], [280]],
            ],
            'a grade is not news again when its rule is resumed' => [
                self::spec([[-300, 600]], [[-300, -290], [-300, -290]], [
                    'home' => 0, 'cats' => [], 'conditions' => [['graded']], 'law' => true,
                ], [
                    [1, 'create', 0], [10, 'law', 0], [50, 'graded', 0, 0, 0], [148, 'pause', 0], [150, 'resume', 0],
                    [290, 'graded', 0, 1, 264], [300, 'law', 0],
                ]),
                [1 => [290]],
            ],
            'a repetition waits for its number of times in a course with no end date' => [
                self::spec([[-300, null]], [[-300, -160]], [
                    'conditions' => [['away', 7], ['count', 3, 14]], 'times' => 3,
                ], [[1, 'create', 0]]),
                [[8, 344]],
            ],
            'a repetition waits for the event its exception is about' => [
                self::spec([[-300, null, 0, 400]], [[-300, -290]], [
                    'home' => 0, 'cats' => [], 'conditions' => [['weekdays', range(0, 6)]], 'exceptions' => [['exam', 14]],
                    'times' => 4,
                ], [[1, 'create', 0]]),
                [[1, 25, 49, 401]],
            ],
            'an upgraded rule for the whole course goes on with those it had begun with' => [
                self::spec([[-5440, null]], [[-5488, null], [-5488, null]], [
                    'conditions' => [['dates', -2, 14]], 'law' => true, 'times' => 2, 'every' => 3, 'made' => -672,
                ], [], true),
                [[-48, 24], [-48, 24]],
            ],
            'a repetition waits for its days however long they take' => [
                self::spec([[-496, null]], [[-544, -132]], [
                    'conditions' => [['weekdays', [2, 3]]], 'exceptions' => [['dates', 4, 10]], 'times' => 3,
                ], [[7, 'create', 0]]),
                [[24, 48, 360]],
            ],
            'an upgraded repetition its days held for long goes on when its course begins' => [
                self::spec([[360, null]], [[-48, null]], [
                    'conditions' => [['weekdays', [0, 2]]], 'exceptions' => [['dates', 0, 8]], 'times' => 2, 'every' => 2,
                    'made' => -2328,
                ], [], true),
                [[-24, 360]],
            ],
            'who joins late is told of a rule for some days of the week' => [
                self::spec([[-645, null]], [[-693, -76]], ['conditions' => [['weekdays', [1, 4]]]], [
                    [4, 'create', 0], [200, 'enrol', 0, 1],
                ]),
                [[4], [248]],
            ],
            'who joins late is told what an upgraded rule had sent student by student' => [
                self::spec([[-985, null]], [[-1033, -900]], [
                    'conditions' => [['start', 13]], 'law' => true, 'times' => 3, 'every' => 1, 'made' => -5616,
                ], [[74, 'enrol', 0, 1]], true),
                [[-673, -649, -625], [74]],
            ],
            'who joined late is told nothing again by a second role or by enrolling again' => [
                self::spec([[-23, null]], [[-48, null]], ['conditions' => [['start', 1]], 'times' => 3], [
                    [1, 'create', 0], [100, 'enrol', 0, 1], [200, 'again', 0, 1], [300, 'leave', 0, 1], [310, 'enrol', 0, 1],
                    [400, 'noise', 0, 0, 1],
                ]),
                [[1, 25, 49], [100]],
            ],
            'who joins before the last time has that one too, and nothing after it' => [
                self::spec([[-23, null]], [[-48, null]], ['conditions' => [['start', 1]], 'times' => 3], [
                    [1, 'create', 0], [30, 'enrol', 0, 1], [40, 'again', 0, 1], [200, 'again', 0, 1],
                ]),
                [[1, 25, 49], [30, 54]],
            ],
            'who left is told once, back in the course, what went out meanwhile' => [
                self::spec([[-23, null]], [[-48, null], [-48, null]], ['conditions' => [['start', 1]], 'times' => 4], [
                    [1, 'create', 0], [10, 'leave', 0, 1], [100, 'enrol', 0, 1], [200, 'again', 0, 1],
                ]),
                [[1, 25, 49, 73], [1, 100]],
            ],
            'who joins late and is held back is told of new content when that is undone' => [
                self::spec([[-300, null]], [[-300, -290]], [
                    'home' => 0, 'cats' => [], 'conditions' => [['news']], 'exceptions' => [['done']],
                ], [
                    [1, 'create', 0], [20, 'news', 0], [44, 'enrol', 0, 1], [44, 'done', 0, 1], [60, 'save', 0, 0, ['text']],
                    [100, 'undone', 0, 1],
                ]),
                [[20], [100]],
            ],
        ];
    }

    /**
     * A timeline of a site rule assigned to the category of its courses.
     *
     * @param array $courses Each: start, end, category, 0 by default, and the hour of an event, none by default
     * @param array $students Those of the first course: when they enrolled and were last there
     * @param array $rule What the rule has other than a rule of the site that goes out once
     * @param array $ops The operations
     * @param bool $upgrade Whether the rule comes from the version before
     * @return array
     */
    private static function spec(array $courses, array $students, array $rule, array $ops, bool $upgrade = false): array {
        $nobody = ['from' => null, 'first' => null, 'visits' => [], 'grouped' => null];
        $people = array_fill(0, count($courses), array_fill(0, 3, $nobody));
        foreach ($students as $s => [$from, $visit]) {
            $people[0][$s] = ['from' => $from, 'first' => $visit, 'visits' => array_filter([$visit]), 'grouped' => null];
        }

        return [
            'upgrade' => $upgrade, 'stopped' => 0,
            'courses' => array_map(fn(array $course): array => [
                'start' => $course[0], 'end' => $course[1], 'cat' => $course[2] ?? 0, 'news' => [], 'exam' => $course[3] ?? null,
            ], $courses),
            'people' => $people, 'law' => [true, true, true], 'ops' => $ops,
            'rules' => [$rule + [
                'home' => 'site', 'cats' => [0], 'courses' => [], 'exceptions' => [], 'law' => false, 'times' => 1, 'every' => 1,
                'made' => null, 'tutor' => false,
            ]],
        ];
    }

    /**
     * What broke a promise once does not any more, and those the rule is for are told.
     *
     * @param array $spec The timeline
     * @param array $expected Hours of the messages by student of the first course
     * @return void
     */
    #[DataProvider('found')]
    public function test_a_promise_once_broken_holds(array $spec, array $expected): void {
        $this->assertSame([], $this->live($spec));
        // Who is told in one run comes in the order the database gives; the hours of each keep theirs.
        $sent = $this->timeline->sent;
        ksort($sent);
        foreach ($sent as $r => $courses) {
            ksort($courses);
            foreach ($courses as $c => $students) {
                ksort($students);
                $courses[$c] = $students;
            }
            $sent[$r] = $courses;
        }
        $this->assertSame([0 => [0 => $expected]], $sent);
    }

    /**
     * Live a timeline.
     *
     * @param array $spec The timeline
     * @return array What was not kept, as keys
     */
    private function live(array $spec): array {
        global $DB;

        $this->timeline = new timeline($spec);
        $this->ids = [];
        $this->build($spec);
        $ops = $spec['ops'];
        for ($hour = 0; $hour < timeline::LENGTH; $hour++) {
            while ($ops && $ops[0][0] <= $hour) {
                $op = array_shift($ops);
                $this->at($hour);
                if ($this->timeline->happen([$hour] + $op)) {
                    $this->happen([$hour] + $op);
                }
            }
            if ($this->timeline->cron !== null) {
                $this->cron($hour, $spec);
            }
            if ($hour % 6 === 5) {
                foreach ([...$this->timeline->owes($hour), ...$this->timeline->forgets($hour)] as [$r, $c, $s, $why]) {
                    $this->timeline->broken["{$why} of rule {$r} in course {$c} to {$s}"] ??= $hour;
                }
            }
        }
        // Nothing of this timeline is left to run in the next.
        foreach ($this->ids['rule'] ?? [] as $id) {
            $DB->set_field('notificationsagent_rule', 'status', rule::PAUSE_RULE, ['id' => $id]);
            $DB->delete_records('notificationsagent_triggers', ['ruleid' => $id]);
        }
        notificationsagent::invalidate_conditions_cache();

        return $this->timeline->broken;
    }

    /**
     * Cut a timeline down to what still breaks a promise.
     *
     * @param array $spec The timeline
     * @param string $kind The promise
     * @return array
     */
    private function shrink(array $spec, string $kind): array {
        $breaks = function (array $spec) use ($kind): bool {
            $messages = $this->messages;
            try {
                return (bool) array_filter(array_keys($this->live($spec)), fn($broken) => str_starts_with($broken, $kind));
            } catch (\Throwable $e) {
                return false;
            } finally {
                $this->messages = $messages;
            }
        };
        foreach (array_reverse(array_keys($spec['rules'])) as $r) {
            $less = $spec;
            $less['rules'][$r] = null;
            $spec = count(array_filter($less['rules'])) && $breaks($less) ? $less : $spec;
        }
        do {
            $before = count($spec['ops']);
            for ($o = $before - 1; $o >= 0; $o--) {
                $less = $spec;
                array_splice($less['ops'], $o, 1);
                $spec = $breaks($less) ? $less : $spec;
            }
        } while (count($spec['ops']) < $before);
        foreach (array_keys(array_filter($spec['rules'])) as $r) {
            foreach (['conditions', 'exceptions'] as $list) {
                foreach (array_keys($spec['rules'][$r][$list]) as $e) {
                    $less = $spec;
                    array_splice($less['rules'][$r][$list], $e, 1);
                    $valid = $less['rules'][$r]['conditions'] || $less['rules'][$r]['law'];
                    $spec = $valid && $breaks($less) ? $less : $spec;
                }
            }
            $less = $spec;
            [$less['rules'][$r]['tutor'], $less['rules'][$r]['courses']] = [false, []];
            $spec = $breaks($less) ? $less : $spec;
        }
        foreach ($spec['people'] as $c => $people) {
            foreach (array_keys($people) as $s) {
                $less = $spec;
                $less['people'][$c][$s] = ['from' => null, 'first' => null, 'visits' => [], 'grouped' => null];
                $spec = $breaks($less) ? $less : $spec;
            }
        }

        return $spec;
    }

    /**
     * Put the clock at an hour, as a new process.
     *
     * @param int $hour The hour
     * @return void
     */
    private function at(int $hour): void {
        $this->clock->set_to(self::EPOCH + $hour * HOURSECS);
        notificationsagent::reset_course_visibility_cache();
        rule::reset_isgeneric_cache();
    }

    /**
     * Do something and tell the plugin of it at the timeline's time: core stamps its events with the machine's.
     *
     * @param \Closure $action What is done
     * @param bool $tell Whether the plugin hears of it
     * @return mixed What it returns
     */
    private function do(\Closure $action, bool $tell = true) {
        $sink = $this->redirectEvents();
        $result = $action();
        $events = $sink->get_events();
        $sink->close();
        $data = new \ReflectionProperty(\core\event\base::class, 'data');
        $dispatched = new \ReflectionProperty(\core\event\base::class, 'dispatched');
        foreach ($tell ? $events : [] as $event) {
            $data->setValue($event, ['timecreated' => $this->clock->time()] + $data->getValue($event));
            $dispatched->setValue($event, false);
            \core\event\manager::dispatch($event);
        }

        return $result;
    }

    /**
     * Write what the timeline begins with.
     *
     * @param array $spec The timeline
     * @return void
     */
    private function build(array $spec): void {
        $this->at(0);
        $this->do(function () use ($spec): void {
            global $DB;

            $generator = $this->getDataGenerator();
            $this->ids['cat'][0] = $generator->create_category()->id;
            $this->ids['cat'][1] = $generator->create_category(['parent' => $this->ids['cat'][0]])->id;
            $this->ids['cat'][2] = $generator->create_category()->id;
            $this->ids['tutor'] = $generator->create_user()->id;
            foreach ($spec['law'] as $s => $law) {
                $this->ids['user'][$s] = $generator->create_user(['department' => $law ? 'Law' : 'Arts'])->id;
            }
            foreach ($spec['courses'] as $c => $course) {
                $id = $generator->create_course([
                    'startdate' => self::EPOCH + $course['start'] * HOURSECS,
                    'enddate' => $course['end'] === null ? 0 : self::EPOCH + $course['end'] * HOURSECS,
                    'category' => $this->ids['cat'][$course['cat']],
                    'fullname' => "C{$c}", 'enablecompletion' => 1,
                ])->id;
                $this->ids['course'][$c] = $id;
                $this->ids['group'][$c] = $generator->create_group(['courseid' => $id])->id;
                $this->ids['page'][$c] = $generator->create_module('page', ['course' => $id], ['completion' => 1])->cmid;
                $assign = $generator->create_module('assign', ['course' => $id]);
                $this->ids['assign'][$c] = $assign->cmid;
                $this->ids['instance'][$c] = $assign->id;
                if (isset($course['exam'])) {
                    $this->ids['exam'][$c] = $generator->create_event([
                        'eventtype' => 'course', 'courseid' => $id, 'timestart' => self::EPOCH + $course['exam'] * HOURSECS,
                    ])->id;
                }
                foreach ($spec['people'][$c] as $s => $person) {
                    if ($person['from'] === null) {
                        continue;
                    }
                    $this->enrol($c, $s, $person['from']);
                    if ($person['grouped'] !== null) {
                        groups_add_member($this->ids['group'][$c], $this->ids['user'][$s]);
                        $DB->set_field('groups_members', 'timeadded', self::EPOCH + $person['grouped'] * HOURSECS, [
                            'groupid' => $this->ids['group'][$c], 'userid' => $this->ids['user'][$s],
                        ]);
                    }
                    if ($person['first'] !== null) {
                        $where = ['userid' => $this->ids['user'][$s], 'courseid' => $id];
                        $DB->insert_record('notificationsagent_crseview', (object) ($where + [
                            'firstaccess' => self::EPOCH + $person['first'] * HOURSECS,
                        ]));
                        $DB->insert_record('user_lastaccess', (object) ($where + [
                            'timeaccess' => self::EPOCH + max($person['visits']) * HOURSECS,
                        ]));
                    }
                }
            }
        }, false);
        if ($spec['upgrade']) {
            foreach ($spec['rules'] as $r => $rule) {
                if ($rule) {
                    $this->do(fn() => $this->create($r), false);
                }
            }
            $this->upgrade();
        }
    }

    /**
     * Enrol a student, as of an hour.
     *
     * @param int $c Course
     * @param int $s Student
     * @param int $hour The hour
     * @return void
     */
    private function enrol(int $c, int $s, int $hour): void {
        global $DB;

        $this->getDataGenerator()->enrol_user($this->ids['user'][$s], $this->ids['course'][$c], 'student');
        $DB->set_field_select(
            'user_enrolments',
            'timecreated',
            self::EPOCH + $hour * HOURSECS,
            'userid = ? AND enrolid IN (SELECT id FROM {enrol} WHERE courseid = ?)',
            [$this->ids['user'][$s], $this->ids['course'][$c]]
        );
    }

    /**
     * Do an operation of the timeline.
     *
     * @param array $op Its hour, name and arguments
     * @return void
     */
    private function happen(array $op): void {
        global $DB;

        [, $name, $first] = $op + [2 => null];
        if (in_array($name, ['stop', 'start'])) {
            return;
        }
        if ($name === 'noise') {
            $ruleid = $this->ids['rule'][$first];
            $DB->insert_record('notificationsagent_triggers', (object) [
                'ruleid' => $ruleid, 'courseid' => $this->ids['course'][$op[3]], 'startdate' => $this->clock->time(),
                'userid' => $op[4] === null ? notificationsagent::GENERIC_USERID : $this->ids['user'][$op[4]],
                'conditionid' => $DB->get_field('notificationsagent_condition', 'MIN(id)', ['ruleid' => $ruleid]),
            ]);
            return;
        }
        if ($name === 'law') {
            $DB->set_field('user', 'department', $this->timeline->law[$first]['on'] ? 'Law' : 'Arts', [
                'id' => $this->ids['user'][$first],
            ]);
            return;
        }
        if (in_array($name, ['create', 'save', 'assign', 'pause', 'resume'])) {
            $this->do(fn() => match ($name) {
                'create' => $this->create($first),
                'save' => $this->save($first, $op[3]),
                'assign' => $this->assign($first),
                default => update_rule_status::execute($this->ids['rule'][$first], $name === 'pause'),
            });
            return;
        }
        $courseid = $this->ids['course'][$first];
        $userid = isset($op[3]) && $name !== 'move' ? $this->ids['user'][$op[3]] : 0;
        $where = ['courseid' => $courseid, 'userid' => $userid];
        switch ($name) {
            case 'hide':
            case 'show':
                $this->do(fn() => update_course((object) ['id' => $courseid, 'visible' => (int) ($name === 'show')]));
                break;
            case 'move':
                $this->do(fn() => update_course((object) ['id' => $courseid, 'category' => $this->ids['cat'][$op[3]]]));
                break;
            case 'news':
                $this->do(fn() => $this->getDataGenerator()->create_module('page', ['course' => $courseid]));
                break;
            case 'visit':
                $DB->delete_records('user_lastaccess', $where);
                $DB->insert_record('user_lastaccess', (object) ($where + ['timeaccess' => $this->clock->time()]));
                $this->setUser($userid);
                $this->do(fn() => \core\event\course_viewed::create([
                    'context' => \context_course::instance($courseid),
                ])->trigger());
                $this->setAdminUser();
                break;
            case 'done':
            case 'undone':
                $this->do(function () use ($courseid, $userid, $first, $name): void {
                    global $DB;

                    $cmid = $this->ids['page'][$first];
                    (new \completion_info(get_course($courseid)))->update_state(
                        get_coursemodule_from_id('', $cmid),
                        $name === 'done' ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE,
                        $userid
                    );
                    $DB->set_field('course_modules_completion', 'timemodified', $this->clock->time(), [
                        'coursemoduleid' => $cmid, 'userid' => $userid,
                    ]);
                });
                break;
            case 'submitted':
                get_file_storage()->create_file_from_string([
                    'contextid' => \context_module::instance($this->ids['assign'][$first])->id,
                    'component' => 'assignsubmission_file', 'filearea' => 'submission_files', 'filepath' => '/',
                    'filename' => 'work.txt', 'itemid' => $op[0] * 10 + $op[3], 'userid' => $userid,
                    'timecreated' => $this->clock->time(), 'timemodified' => $this->clock->time(),
                ], 'Work');
                break;
            case 'withdrawn':
                $contextid = \context_module::instance($this->ids['assign'][$first])->id;
                foreach (get_file_storage()->get_area_files($contextid, 'assignsubmission_file', 'submission_files') as $file) {
                    if ((int) $file->get_userid() === (int) $userid) {
                        $file->delete();
                    }
                }
                break;
            case 'graded':
                // As an assignment does when its identities are revealed: the gradebook gets the time it was marked.
                $this->do(fn() => grade_update('mod/assign', $courseid, 'mod', 'assign', $this->ids['instance'][$first], 0, [
                    'userid' => $userid, 'rawgrade' => 80, 'dategraded' => $this->clock->time() - ($op[4] ?? 0) * HOURSECS,
                ]));
                break;
            case 'group':
                $this->do(function () use ($userid, $first, $op): void {
                    global $DB;

                    $groupid = $this->ids['group'][$first];
                    if ($this->timeline->people[$first][$op[3]]['grouped'] === null) {
                        groups_remove_member($groupid, $userid);
                        return;
                    }
                    groups_add_member($groupid, $userid);
                    $DB->set_field('groups_members', 'timeadded', $this->clock->time(), [
                        'groupid' => $groupid, 'userid' => $userid,
                    ]);
                });
                break;
            case 'again':
                $context = \context_course::instance($courseid);
                role_unassign($this->secondrole, $userid, $context->id);
                $this->do(fn() => role_assign($this->secondrole, $userid, $context->id));
                break;
            case 'enrol':
                $this->do(fn() => $this->enrol($first, $op[3], $op[0]));
                break;
            default:
                $plugin = enrol_get_plugin('manual');
                $instance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual'], '*', MUST_EXIST);
                $this->do(fn() => $name === 'leave'
                    ? $plugin->unenrol_user($instance, $userid)
                    : $plugin->update_user_enrol(
                        $instance,
                        $userid,
                        $name === 'activate' ? ENROL_USER_ACTIVE : ENROL_USER_SUSPENDED
                    ));
        }
    }

    /**
     * Write a rule in the editor, and assign it where the timeline says.
     *
     * @param int $r Rule
     * @return void
     */
    private function create(int $r): void {
        global $DB;

        $rule = $this->timeline->rules[$r];
        $actions = [
            'new1' => ['pluginname' => 'messageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT],
        ];
        $fields = [
            'new1_messageagent_title' => 'Title',
            'new1_messageagent_message' => ['text' => "R{$r} {Course_FullName}", 'format' => FORMAT_HTML],
        ];
        if ($rule['tutor']) {
            $actions['new2'] = ['pluginname' => 'usermessageagent', 'action' => editrule_form::FORM_JSON_ACTION_INSERT];
        }
        $created = new rule();
        $created->save_form($this->form($r, 0, $rule['home'], [
            editrule_form::FORM_JSON_ACTION => json_encode(['new1' => $actions['new1']]),
        ] + $fields));
        $this->ids['rule'][$r] = (int) $created->get_id();
        if ($rule['tutor']) {
            // The editor lists the course's users only; the engine asks no such thing.
            $DB->insert_record('notificationsagent_action', (object) [
                'ruleid' => $created->get_id(), 'type' => 'action', 'pluginname' => 'usermessageagent',
                'parameters' => json_encode([
                    'title' => 'Title', 'message' => ['text' => "R{$r} {Course_FullName}"], 'user' => $this->ids['tutor'],
                ]),
            ]);
        }
        if ($rule['cats'] || $rule['courses']) {
            $this->assign($r);
        }
    }

    /**
     * Assign a rule where the timeline says now.
     *
     * @param int $r Rule
     * @return void
     */
    private function assign(int $r): void {
        rule_assignment::set_assigned_contexts(
            $this->ids['rule'][$r],
            array_map(fn(int $cat): int => (int) $this->ids['cat'][$cat], $this->timeline->rules[$r]['cats']),
            array_map(fn(int $c): int => (int) $this->ids['course'][$c], $this->timeline->rules[$r]['courses'])
        );
    }

    /**
     * Save a rule as it is now in the timeline.
     *
     * @param int $r Rule
     * @param int|string $where The course the editor is open in, or 'site'
     * @return void
     */
    private function save(int $r, $where): void {
        rule::create_instance($this->ids['rule'][$r])->save_form($this->form($r, $this->ids['rule'][$r], $where, []));
    }

    /**
     * What the editor posts for a rule.
     *
     * @param int $r Rule
     * @param int $ruleid Its id; 0 for a new one
     * @param int|string $where The course the editor is open in, or 'site'
     * @param array $fields More fields
     * @return \stdClass
     */
    private function form(int $r, int $ruleid, $where, array $fields): \stdClass {
        global $DB;

        $names = [
            'start' => 'coursestart', 'away' => 'sessionend', 'first' => 'sessionstart', 'news' => 'activitynewcontent',
            'done' => 'activitycompleted', 'submitted' => 'activitylastsend', 'grouped' => 'usergroupadd',
            'weekdays' => 'weekdays', 'weekend' => 'weekend', 'dates' => 'ondates', 'graded' => 'itemgraded',
            'exam' => 'calendareventto', 'count' => 'numberoftimes',
        ];
        $rule = $this->timeline->rules[$r];
        foreach (['conditions' => 0, 'exceptions' => 1] as $list => $complementary) {
            $stored = $ruleid ? $DB->get_records_select_menu(
                'notificationsagent_condition',
                "ruleid = ? AND complementary = ? AND pluginname <> 'ac'",
                [$ruleid, $complementary],
                '',
                'pluginname, id'
            ) : [];
            $elements = [];
            foreach ($rule[$list] as $i => $element) {
                $name = $names[$element[0]];
                $id = $stored[$name] ?? "new{$i}";
                $elements[$id] = [
                    'pluginname' => $name,
                    'action' => isset($stored[$name])
                        ? editrule_form::FORM_JSON_ACTION_UPDATE : editrule_form::FORM_JSON_ACTION_INSERT,
                ];
                unset($stored[$name]);
                $values = match ($element[0]) {
                    'weekdays' => array_combine(
                        array_map(fn(int $day): string => "dayofweek{$day}", range(0, 6)),
                        array_map(fn(int $day): int => (int) in_array($day, $element[1]), range(0, 6))
                    ),
                    'dates' => [
                        'startdate' => self::EPOCH + $element[1] * DAYSECS, 'enddate' => self::EPOCH + $element[2] * DAYSECS,
                    ],
                    'news' => ['modname' => 'page'],
                    'done' => ['cmid' => $this->ids['page'][$rule['home']]],
                    'grouped' => ['cmid' => $this->ids['group'][$rule['home']]],
                    'submitted' => [
                        'cmid' => $this->ids['assign'][$rule['home']], 'days' => $element[1], 'hours' => 0, 'minutes' => 0,
                    ],
                    'graded' => ['cmid' => $this->grade_item($rule['home']), 'op' => 1, 'grade' => 50],
                    'exam' => [
                        'cmid' => $this->ids['exam'][$rule['home']], 'days' => $element[1], 'hours' => 0, 'minutes' => 0,
                    ],
                    'count' => ['times' => $element[1], 'days' => $element[2], 'hours' => 0, 'minutes' => 0],
                    'weekend' => [],
                    default => ['days' => $element[1], 'hours' => 0, 'minutes' => 0],
                };
                foreach ($values as $field => $value) {
                    $fields["{$id}_{$name}_{$field}"] = $value;
                }
            }
            foreach ($stored as $name => $id) {
                $elements[$id] = ['pluginname' => $name, 'action' => editrule_form::FORM_JSON_ACTION_DELETE];
            }
            $fields[$complementary ? editrule_form::FORM_JSON_EXCEPTION : editrule_form::FORM_JSON_CONDITION]
                = json_encode($elements);
        }

        return (object) ($fields + [
            'title' => "R{$r}", 'type' => rule::RULE_TYPE, 'timesfired' => $rule['times'],
            'courseid' => $where === 'site' ? SITEID : $this->ids['course'][$where],
            'runtime_group' => ['runtime_days' => $rule['every'], 'runtime_hours' => 0, 'runtime_minutes' => 0],
            editrule_form::FORM_JSON_AC => $rule['law'] ? self::LAW : '{"op":"&","c":[],"showc":[]}',
            editrule_form::FORM_JSON_ACTION => '[]',
        ]);
    }

    /**
     * The grade item of a course's assignment.
     *
     * @param int $c Course
     * @return int
     */
    private function grade_item(int $c): int {
        global $DB;

        return (int) $DB->get_field('grade_items', 'id', [
            'itemtype' => 'mod', 'itemmodule' => 'assign', 'iteminstance' => $this->ids['instance'][$c],
        ], MUST_EXIST);
    }

    /**
     * Run what the cron runs in an hour.
     *
     * @param int $hour The hour
     * @param array $spec The timeline
     * @return void
     */
    private function cron(int $hour, array $spec): void {
        global $DB;

        $this->at($hour);
        foreach (
            $DB->get_records_select(
                'task_adhoc',
                'component = ? AND nextruntime <= ?',
                ['local_notificationsagent', max(time(), $this->clock->time())],
                'id'
            ) as $record
        ) {
            $task = \core\task\manager::adhoc_task_from_record($record);
            $DB->delete_records('task_adhoc', ['id' => $record->id]);
            $task->execute();
        }
        if ($hour % 6 === 0) {
            ob_start();
            $names = $DB->get_fieldset_sql('SELECT DISTINCT pluginname FROM {notificationsagent_condition}');
            foreach (array_intersect($hour % 24 === 0 ? $names : ['ac'], $names) as $name) {
                $class = "\\notificationscondition_{$name}\\task\\{$name}_crontask";
                if (class_exists($class)) {
                    $task = \core\task\manager::get_default_scheduled_task($class);
                    $task->set_timestarted($this->clock->time());
                    $task->execute();
                }
            }
            ob_end_clean();
        }
        if ($DB->record_exists_select('notificationsagent_triggers', 'startdate <= ?', [$this->clock->time()])) {
            $task = \core\task\manager::get_default_scheduled_task(notificationsagent_trigger_cron::class);
            $task->set_timestarted($this->clock->time());
            ob_start();
            $task->execute();
            $output = ob_get_clean();
            if (str_contains($output, ' failed in course ')) {
                $this->timeline->broken["Failure of {$output}"] = $hour;
            }
            $this->judge($hour);
        }
    }

    /**
     * Let the timeline judge the messages of an hour.
     *
     * @param int $hour The hour
     * @return void
     */
    private function judge(int $hour): void {
        global $DB;

        $about = [];
        $tutor = [];
        foreach ($this->sink->get_messages() as $message) {
            if (!preg_match('/R(\d+) C(\d+)/', $message->fullmessage, $found)) {
                continue;
            }
            [, $r, $c] = array_map('intval', $found);
            $this->messages++;
            $to = (int) ($message->useridto ?? $DB->get_field_select(
                'message_conversation_members',
                'userid',
                'conversationid = ? AND userid <> ?',
                [$message->conversationid, $message->useridfrom],
                MUST_EXIST
            ));
            if ($to == $this->ids['tutor']) {
                $tutor["{$r}/{$c}"] = [$r, $c];
                continue;
            }
            $s = array_search($to, $this->ids['user']);
            $why = $this->timeline->refuses($r, $c, $s, $hour);
            if ($why) {
                $this->timeline->broken["{$why} of rule {$r} in course {$c} to {$s} at {$hour}"] = $hour;
            }
            $about[] = [$r, $c, $s];
        }
        // A tutor is told about students the rule goes out for, in the same run.
        foreach ($tutor as $key => [$r, $c]) {
            if (!array_filter($about, fn(array $one): bool => [$one[0], $one[1]] === [$r, $c])) {
                $this->timeline->broken["R1 tutor told about nobody of rule {$key} at {$hour}"] = $hour;
            }
        }
        foreach ($about as [$r, $c, $s]) {
            $now = array_column(array_filter($about, fn(array $one): bool => [$one[0], $one[1]] === [$r, $c]), 2);
            if ($this->timeline->tells_again($r, $c, $s, $now)) {
                $this->timeline->broken["R6 told again of rule {$r} in course {$c} to {$s} at {$hour}"] = $hour;
            }
        }
        foreach ($about as [$r, $c, $s]) {
            $this->timeline->sent[$r][$c][$s][] = $hour;
        }
        $this->sink->clear();
    }

    /**
     * Turn the rules into what the version before the upgrade left, and upgrade.
     *
     * @return void
     */
    private function upgrade(): void {
        global $CFG, $DB;

        $DB->delete_records('notificationsagent_triggers');
        $DB->delete_records('notificationsagent_cache');
        $DB->delete_records('notificationsagent_launched');
        foreach ($this->ids['rule'] as $r => $ruleid) {
            $made = self::EPOCH + $this->timeline->rules[$r]['made'] * HOURSECS;
            $DB->set_field('notificationsagent_rule', 'createdat', $made, ['id' => $ruleid]);
        }
        $DB->delete_records('task_adhoc', ['component' => 'local_notificationsagent']);
        $time = fn(int $hour): int => self::EPOCH + $hour * HOURSECS;
        foreach ($this->timeline->past() as [$r, $c, $s, $fired, $last, $next, $news]) {
            $ruleid = $this->ids['rule'][$r];
            $rule = $this->timeline->rules[$r];
            $userid = $s === null ? notificationsagent::GENERIC_USERID : $this->ids['user'][$s];
            if ($s === null && $rule['tutor'] && $fired) {
                // It counted for the person an action names.
                $userid = $this->ids['tutor'];
            }
            $where = ['ruleid' => $ruleid, 'courseid' => $this->ids['course'][$c]];
            $conditions = $DB->get_records('notificationsagent_condition', ['ruleid' => $ruleid], 'id');
            $condition = reset($conditions);
            if ($fired) {
                $DB->insert_record('notificationsagent_launched', (object) ($where + [
                    'userid' => $userid, 'timesfired' => $fired, 'timecreated' => $time($last), 'timemodified' => $time($last),
                ]));
                $actionid = $DB->get_field('notificationsagent_action', 'MIN(id)', ['ruleid' => $ruleid]);
                foreach ($s === null ? $this->timeline->sent[$r][$c] : [$s => $this->timeline->sent[$r][$c][$s]] as $to => $hours) {
                    foreach ($hours as $hour) {
                        $DB->insert_record('notificationsagent_report', (object) ($where + [
                            'userid' => $this->ids['user'][$to], 'actionid' => $actionid, 'timestamp' => $time($hour),
                            'actiondetail' => '{}',
                        ]));
                    }
                }
            }
            $DB->insert_record('notificationsagent_triggers', (object) ($where + [
                'userid' => $userid, 'startdate' => $time($next), 'conditionid' => $condition->id,
                'ruleoff' => $fired ? $time($last) : null,
            ]));
            foreach ($conditions as $condition) {
                if ($condition->pluginname !== 'activitynewcontent' || $news !== null) {
                    $DB->insert_record('notificationsagent_cache', (object) [
                        'courseid' => $where['courseid'], 'userid' => $userid, 'conditionid' => $condition->id,
                        'pluginname' => $condition->pluginname, 'startdate' => $time($news ?? $next),
                    ]);
                }
            }
        }

        require_once($CFG->dirroot . '/local/notificationsagent/db/upgradelib.php');
        local_notificationsagent_upgrade_named_recipients();
        local_notificationsagent_upgrade_count_students();
        local_notificationsagent_upgrade_record_saves();
        local_notificationsagent_upgrade_drop_old_triggers(self::EPOCH);
    }
}
