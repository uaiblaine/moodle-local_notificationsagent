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
 * A few weeks in the life of some courses and rules, and what the plugin promises about them.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\tests;

/**
 * The model of a timeline: it draws one, follows it, and judges each message by the promises in the README alone.
 *
 * Nothing here reads the plugin's code or tables, so the engine and its judge cannot share a mistake. Every moment is an
 * hour: 0 is the Monday the timeline begins, and what came before is negative.
 *
 * A timeline is plain data, so it can be printed, cut down and kept as a test:
 * - courses: start, end (null for none), cat (0, 1 below it, or 2 beside it), news (hours), exam (the hour of an event);
 * - people: by course and student, from (when they enrolled), first and last visit, grouped;
 * - law: by student, whether they meet the restriction;
 * - rules: home (a course or 'site'), cats, courses, conditions, exceptions, law, times, every (days), made, tutor;
 * - upgrade: whether the rules come from the version before, and stopped, how many days its cron had not run;
 * - ops: hour, name and arguments, in order.
 */
final class timeline {
    /** @var int Hours in a day */
    public const DAY = 24;
    /** @var int How long after it fell due a date is still told */
    public const WEEK = 168;
    /** @var int Hours a course of the site lasts by default */
    private const LASTS = 8760;
    /** @var int Hours a timeline lasts */
    public const LENGTH = 624;
    /** @var int Long before anything */
    private const EVER = -1000000;
    /** @var string[] Elements that only choose when, days or not */
    private const WHEN = ['weekdays', 'weekend', 'dates', 'exam', 'count'];
    /** @var string[] Elements about something the student does, or does not do */
    private const ACTS = ['away', 'first', 'done', 'submitted'];
    /** @var string[] Elements asked of each student */
    private const PERSONAL = ['away', 'first', 'done', 'submitted', 'grouped', 'graded', 'count'];

    /** @var array The timeline */
    public array $spec;
    /** @var array The rules as they are now */
    public array $rules = [];
    /** @var array The courses as they are now */
    public array $courses = [];
    /** @var array By course and student, what they have done there */
    public array $people = [];
    /** @var array By student, whether they meet the restriction and since when */
    public array $law = [];
    /** @var array Hours of the messages, by rule, course and student */
    public array $sent = [];
    /** @var int|null Since when the cron runs; null while it is stopped */
    public ?int $cron = self::EVER;
    /** @var array When a rule last heard of new content, by rule and course: not before it was written, while it waits or with nobody there */
    private array $heard = [];
    /** @var array Since when nothing keeps a rule from somebody it never wrote to, by rule, course and student */
    private array $free = [];
    /** @var array What was not kept, by what it is about, so each is told once */
    public array $broken = [];

    /**
     * Follow a timeline.
     *
     * @param array $spec The timeline
     */
    public function __construct(array $spec) {
        $this->spec = $spec;
        foreach ($spec['courses'] as $c => $course) {
            $this->courses[$c] = $course + ['visible' => true, 'changed' => self::EVER, 'news' => [], 'exam' => null];
            foreach ($spec['people'][$c] as $s => $person) {
                $this->people[$c][$s] = $person + [
                    'from' => null, 'active' => $person['from'] !== null, 'first' => null, 'visits' => [], 'done' => null,
                    'submitted' => null, 'grouped' => null, 'graded' => null, 'changed' => self::EVER,
                ];
            }
        }
        foreach ($spec['law'] as $s => $law) {
            $this->law[$s] = ['on' => $law, 'changed' => self::EVER];
        }
        foreach ($spec['rules'] as $r => $rule) {
            if ($rule) {
                $this->rules[$r] = $rule + [
                    'active' => true,
                    'saved' => $spec['upgrade'] && $rule['home'] !== 'site' ? [$rule['home'] => $rule['made']] : [],
                    'changed' => self::EVER, 'told' => [], 'over' => [],
                ] + ($spec['upgrade'] ? ['ready' => true] : []);
            }
        }
    }

    // Drawing.

    /**
     * Draw a timeline.
     *
     * @param int $seed The same seed draws the same one
     * @return array
     */
    public static function draw(int $seed): array {
        $dice = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $int = fn(int $from, int $to): int => $dice->getInt($from, $to);
        $pick = fn(array $from) => $from[$dice->getInt(0, count($from) - 1)];
        $chance = fn(int $percent): bool => $dice->getInt(1, 100) <= $percent;

        $upgrade = $chance(40);
        $paststart = -$int(4000, 9500);
        $courses = [
            ['start' => $paststart, 'end' => $chance(50) ? $int(max($paststart + 500, -3000), -30) : null, 'cat' => $pick([0, 1])],
            [
                'start' => -$int(1, 45) * self::DAY + $int(0, 23),
                'end' => $chance(60) ? $int(2, 60) * self::DAY + $int(0, 23) : null,
                'cat' => 0,
            ],
            ['start' => $int(1, 15) * self::DAY, 'end' => $chance(40) ? $int(20, 60) * self::DAY : null, 'cat' => $pick([0, 2])],
        ];
        $people = [];
        foreach ($courses as $c => $course) {
            $courses[$c]['exam'] = $int(3, 25) * self::DAY + $int(0, 23);
            $courses[$c]['news'] = $course['start'] < -200 && $chance(40) ? [$int($course['start'], -30)] : [];
            for ($s = 0; $s < 4; $s++) {
                $from = $chance(80) ? max($course['start'] - 48, self::EVER) : null;
                if ($from !== null && $from > -48) {
                    $from = -48;
                }
                $first = null;
                $visits = [];
                $until = min($chance(70) ? ($course['end'] ?? -2) : -2, -2);
                if ($from !== null && $course['start'] < -30 && $chance(75)) {
                    $first = min($course['start'] + $int(1, 60), -3);
                    $visits = [$c === 0 && $chance(80) ? $int($first, max($first, min($until, -400))) : $int($first, $until)];
                }
                $people[$c][$s] = [
                    'from' => $from, 'first' => $first, 'visits' => $visits,
                    'grouped' => $from !== null && $from < -72 && $chance(20) ? $from + 1 : null,
                ];
            }
        }

        $rules = [];
        $ops = [];
        for ($r = 0, $many = $int(1, 3); $r < $many; $r++) {
            $home = $chance(60) ? 'site' : $pick([0, 1, 1, 2]);
            [$conditions, $law] = $pick([
                [[['start', $int(0, 6)]], false], [[['start', $int(0, 20)]], true],
                [[['start', $int(1, 6)], ['weekdays', [$int(0, 6)]]], false],
                [[['start', $int(0, 4)], ['dates', $int(0, 6), $int(7, 14)]], false],
                [[['away', $int(1, 8)]], false], [[['away', $int(1, 8)]], true],
                [[['away', $int(1, 5)], ['weekdays', [$int(0, 6), $int(0, 6)]]], false],
                [[['away', $int(2, 6)], ['dates', $int(1, 6), $int(7, 14)]], false],
                [[['away', $int(1, 5)], ['start', $int(1, 20)]], false],
                [[['first', $int(1, 6)]], false], [[['first', $int(1, 6)], ['start', $int(1, 12)]], $chance(40)],
                [[['news']], $chance(40)], [[['news'], ['weekdays', [$int(0, 6)]]], false],
                [[], true], [[['weekdays', [$int(0, 6)]]], true], [[['weekdays', [$int(0, 6), $int(0, 6)]]], false],
                [[['dates', $int(-3, 8), $int(9, 14)]], $chance(30)],
                [$home === 'site' ? [['start', 3]] : [['done']], false],
                [$home === 'site' ? [['news']] : [['submitted', $int(0, 6)]], false],
                [$home === 'site' ? [['first', 2]] : [['submitted', $int(1, 3)], ['weekdays', [$int(0, 6), $int(0, 6)]]], false],
                [$home === 'site' ? [['away', 3]] : [['grouped']], false],
                [$home === 'site' ? [['news']] : [['graded']], false],
                [[['away', $int(1, 5)], ['count', $int(2, 3), $int(2, 12)]], false],
                [[$home === 'site' ? ['first', 1] : ['graded'], ['count', $int(2, 3), $int(2, 12)]], false],
            ]);
            $exceptions = !$chance(35) ? [] : [$pick(array_merge(
                [['weekend'], ['first', $int(0, 2)], ['away', $int(2, 7)], ['dates', $int(-1, 4), $int(5, 12)]],
                $home === 'site' ? [] : [
                    ['grouped'], ['exam', $int(2, 16)], ['exam', $int(2, 16)], ['done'], ['submitted', $int(1, 3)],
                ]
            ))];
            $used = array_column($conditions, 0);
            $exceptions = array_values(array_filter($exceptions, fn($element) => !in_array($element[0], $used)));
            $rules[$r] = [
                'home' => $home,
                'cats' => $home === 'site' ? [0] : [],
                'courses' => $home === 'site' && $chance(30) ? [$int(0, 2)] : [],
                'conditions' => $conditions, 'exceptions' => $exceptions, 'law' => $law,
                'times' => $chance(50) ? 1 : $int(2, 4), 'every' => $int(1, 7),
                'made' => $upgrade ? -$int(3, 300) * self::DAY : null, 'tutor' => $chance(20),
            ];
            if (!$upgrade) {
                $ops[] = [$int(1, 60), 'create', $r];
            }
        }

        $hour = fn(): int => $int(2, self::LENGTH - 30);
        for ($o = 0, $many = $int(4, 11); $o < $many; $o++) {
            $r = $int(0, count($rules) - 1);
            $c = $pick([0, 1, 1, 2]);
            $s = $int(0, 3);
            $at = $hour();
            $later = min($at + $int(3, 300), self::LENGTH - 5);
            $rulewhere = $rules[$r]['home'] === 'site' ? $pick(['site', 'site', $c]) : $rules[$r]['home'];
            $what = $pick([
                'visit', 'visit', 'visit', 'visit', 'visit', 'save', 'save', 'save', 'assign', 'pause', 'hide',
                'enrol', 'enrol', 'again', 'leave', 'news', 'news', 'graded', 'graded', 'done',
                'submitted', 'submitted', 'law', 'group', 'stop', 'move', 'suspend',
                'noise', 'noise', 'noise',
            ]);
            array_push($ops, ...match ($what) {
                'visit' => [[$at, 'visit', $c, $s]],
                'save' => [[$at, 'save', $r, $rulewhere, $pick([
                    ['text'], ['text'], ['times', $int(1, 5)], ['every', $int(1, 7)], ['days', $int(0, 10)],
                    ['condition', ['weekdays', [$int(0, 6)]]], ['condition', ['start', $int(0, 6)]],
                    ['condition', ['away', $int(1, 7)]], ['exception', ['weekend']], ['exception', ['first', 1]],
                    ['exception', ['away', $int(2, 7)]], ['clear'], ['clear'], ['law'], ['swap', ['start', $int(0, 30)]],
                    ['swap', ['away', $int(1, 7)]], ['swap', ['weekdays', [$int(0, 6)]]],
                ])]],
                'assign' => $rules[$r]['home'] !== 'site' ? [] : ($chance(50)
                    ? [[$at, 'assign', $r, [], []], [$later, 'assign', $r, [0], []]]
                    : [[$at, 'assign', $r, [$pick([0, 1, 2])], $chance(50) ? [$c] : []]]),
                'pause' => [[$at, 'pause', $r], [$later, 'resume', $r]],
                'hide' => [[$at, 'hide', $c], [$later, 'show', $c]],
                'enrol' => [[$at, 'enrol', $c, $s]],
                // Another role of a student, as a second enrolment method gives.
                'again' => [[$at, 'again', $c, $s]],
                'leave' => [[$at, 'leave', $c, $s], ...($chance(60) ? [[$later, 'enrol', $c, $s]] : [])],
                'suspend' => [[$at, 'suspend', $c, $s], [$later, 'activate', $c, $s]],
                // Something new, more of it a little later, and somebody who joins after that.
                'news' => [
                    [$at, 'news', $c],
                    ...($chance(50) ? [[min($at + $int(1, 60), self::LENGTH - 5), 'news', $c]] : []),
                    ...($chance(50) ? [[min($at + $int(1, 90), self::LENGTH - 5), 'enrol', $c, $s]] : []),
                ],
                // Marked some hours before the gradebook has it.
                'graded' => [[$at, 'graded', $c, $s, $chance(50) ? 0 : $int(24, 500)]],
                // Somebody writes a trigger for no reason: for a student, or for the whole course.
                'noise' => [[$at, 'noise', $r, $c, $chance(50) ? $s : null]],
                'done' => [[$at, 'done', $c, $s], ...($chance(50) ? [[$later, 'undone', $c, $s]] : [])],
                'submitted' => [[$at, 'submitted', $c, $s], ...($chance(30) ? [[$later, 'withdrawn', $c, $s]] : [])],
                'law' => [[$at, 'law', $s]],
                'group' => [[$at, 'group', $c, $s]],
                'stop' => [[$at, 'stop'], [min($at + $int(6, 260), self::LENGTH - 5), 'start']],
                'move' => [[$at, 'move', 2, $pick([0, 1, 2])]],
            });
        }
        foreach ($rules as $rule) {
            if ($chance(50)) {
                // Somebody nobody had enrolled joins a course of the rule, and gets one enrolment method after another.
                $c = $rule['home'] === 'site' ? $int(1, 2) : $rule['home'];
                $people[$c][3] = ['from' => null, 'first' => null, 'visits' => [], 'grouped' => null];
                $at = $int(150, 420);
                $ops[] = [$at, 'enrol', $c, 3];
                $ops[] = [$at + $int(25, 100), 'again', $c, 3];
                $ops[] = [$at + $int(101, 200), 'again', $c, 3];
            }
        }
        $laws = [$chance(65), $chance(65), $chance(65), $chance(65)];
        if ($chance(50)) {
            // Somebody joins after the rule went out, is held back at once, and let go later: saved meanwhile, or not.
            $r = $int(0, count($rules) - 1);
            $c = $pick([1, 1, 2]);
            $hold = $pick(['done', 'done', 'submitted', 'law']);
            $rules[$r] = [
                'home' => $c, 'cats' => [], 'courses' => [],
                'conditions' => $pick([[['news']], [['news']], [['start', $int(0, 6)]]]),
                'exceptions' => $hold === 'law' ? [] : [$hold === 'done' ? ['done'] : ['submitted', $int(1, 3)]],
                'law' => $hold === 'law',
            ] + $rules[$r];
            // It names an activity of its course, so it is nobody else's.
            $ops = array_values(array_filter($ops, fn(array $op): bool => $op[1] !== 'assign' || $op[2] !== $r));
            foreach ($ops as $i => $op) {
                if ($op[1] === 'save' && $op[2] === $r) {
                    $ops[$i][3] = $c;
                }
            }
            $people[$c][3] = ['from' => null, 'first' => null, 'visits' => [], 'grouped' => null];
            $at = $int(200, 400);
            $let = $at + $int(60, 150);
            if ($hold === 'law') {
                $laws[3] = false;
            }
            array_push($ops, ...match ($hold) {
                'done' => [[$at, 'enrol', $c, 3], [$at, 'done', $c, 3], [$let, 'undone', $c, 3]],
                // They had been there and submitted before.
                'submitted' => [
                    [$at - 120, 'enrol', $c, 3], [$at - 119, 'submitted', $c, 3], [$at - 110, 'leave', $c, 3],
                    [$at, 'enrol', $c, 3], [$let, 'withdrawn', $c, 3],
                ],
                'law' => [[$at, 'enrol', $c, 3], [$let, 'law', 3]],
            });
            $ops[] = [$at - $int(1, 30), 'news', $c];
            if ($chance(60)) {
                $ops[] = [$int($at + 2, $let - 2), 'save', $r, $c, ['text']];
            }
        }
        usort($ops, fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return [
            'seed' => $seed, 'upgrade' => $upgrade, 'stopped' => $upgrade && $chance(20) ? $int(2, 60) : 0,
            'courses' => $courses, 'people' => $people,
            'law' => $laws, 'rules' => $rules, 'ops' => $ops,
        ];
    }

    // What happens.

    /**
     * Follow one operation.
     *
     * @param array $op Its hour, name and arguments
     * @return bool Whether it can happen; one that cannot is skipped
     */
    public function happen(array $op): bool {
        [$at, $name] = $op;
        if (in_array($name, ['create', 'save', 'assign', 'pause', 'resume'])) {
            return isset($this->rules[$op[2]]) && $this->happen_to_rule($op);
        }
        if ($name === 'noise') {
            return isset($this->rules[$op[2]]['ready']);
        }
        if (in_array($name, ['stop', 'start'])) {
            $this->cron = $name === 'stop' ? null : $at;
            return true;
        }
        if ($name === 'law') {
            $this->law[$op[2]] = ['on' => !$this->law[$op[2]]['on'], 'changed' => $at];
            return true;
        }
        $course = &$this->courses[$op[2]];
        if (in_array($name, ['hide', 'show', 'move', 'news'])) {
            if ($name === 'news') {
                $course['news'][] = $at;
                $somebody = in_array(true, array_column($this->people[$op[2]], 'active'), true);
                foreach ($somebody ? $this->rules : [] as $r => $rule) {
                    if (isset($rule['ready']) && $rule['active'] && $course['visible'] && $this->applies($r, $op[2])) {
                        $this->heard[$r][$op[2]] = $at;
                    }
                }
                return true;
            }
            if ($name === 'move') {
                $course['cat'] = $op[3];
            } else if ($course['visible'] === ($name === 'show')) {
                return false;
            } else {
                $course['visible'] = $name === 'show';
            }
            $course['changed'] = $at;
            return true;
        }
        $person = &$this->people[$op[2]][$op[3]];
        $enrolled = $person['from'] !== null;
        $can = match ($name) {
            'enrol' => !$enrolled,
            'leave' => $enrolled,
            'activate' => $enrolled && !$person['active'],
            'visit' => $person['active'] && $course['visible'],
            'submitted' => $person['active'] && $course['visible'],
            'done' => $person['active'] && $course['visible'] && $person['done'] === null,
            'undone' => $person['active'] && $course['visible'] && $person['done'] !== null,
            'withdrawn' => $person['active'] && $course['visible'] && $person['submitted'] !== null,
            'graded' => $person['active'] && $person['graded'] === null,
            default => $person['active'],
        };
        if (!$can) {
            return false;
        }
        switch ($name) {
            case 'visit':
                $person['first'] ??= $at;
                $person['visits'][] = $at;
                return true;
            case 'done':
            case 'submitted':
            case 'graded':
                $person[$name] = $at;
                return true;
            case 'undone':
            case 'withdrawn':
                $person[$name === 'undone' ? 'done' : 'submitted'] = null;
                return true;
            case 'again':
                // They were a student already.
                return true;
            case 'enrol':
                $person = ['from' => $at, 'active' => true] + $person;
                break;
            case 'leave':
                $person = ['from' => null, 'active' => false, 'visits' => [], 'grouped' => null, 'graded' => null] + $person;
                break;
            case 'group':
                $person['grouped'] = $person['grouped'] === null ? $at : null;
                break;
            default:
                $person['active'] = $name === 'activate';
                // No event tells of it: what they missed waits for the rule to go out again.
                $person['back'] = true;
        }
        $person['changed'] = $at;
        return true;
    }

    /**
     * Follow what staff do to a rule.
     *
     * @param array $op Its hour, name, rule and arguments
     * @return bool Whether it can happen
     */
    private function happen_to_rule(array $op): bool {
        [$at, $name, $r] = $op;
        $rule = $this->rules[$r];
        if (isset($rule['ready']) === ($name === 'create')) {
            return false;
        }
        if ($rule['tutor'] && in_array($name, ['pause', 'resume'])) {
            // The tutor is nobody the editor offers, so such a rule cannot be resumed.
            return false;
        }
        switch ($name) {
            case 'pause':
            case 'resume':
                if ($rule['active'] === ($name === 'resume')) {
                    return false;
                }
                $rule['active'] = $name === 'resume';
                break;
            case 'assign':
                [$rule['cats'], $rule['courses']] = [$op[3], $op[4]];
                break;
            case 'create':
                $rule['ready'] = true;
                if ($rule['home'] !== 'site') {
                    $rule['saved'][$rule['home']] = $at;
                }
                break;
            case 'save':
                $where = $op[3];
                if ($where !== 'site' && !$this->applies($r, $where)) {
                    return false;
                }
                $before = $rule;
                if (!$this->change($rule, $op[4])) {
                    return false;
                }
                if (self::is_personal($before) && !self::is_personal($rule)) {
                    // From now on it is the whole class's.
                    $rule['shared'] = $at;
                }
                if ($rule['times'] > $before['times']) {
                    // Whom the rule had finished with elsewhere is not its to write to again.
                    foreach ($this->sent[$r] ?? [] as $c => $students) {
                        foreach ($students as $s => $hours) {
                            if ($c !== $where && count($hours) >= $before['times']) {
                                $rule['over'][$c][$s] = $at;
                            }
                        }
                    }
                }
                if ($where !== 'site') {
                    $rule['saved'][$where] = $at;
                    unset($rule['over'][$where]);
                }
                if ($op[4][0] === 'text') {
                    // Changes no date, wherever it is saved.
                    $this->rules[$r] = $rule;
                    return true;
                }
        }
        $rule['changed'] = $at;
        $this->rules[$r] = $rule;
        return true;
    }

    /**
     * Change a rule as a save of it would.
     *
     * @param array $rule The rule
     * @param array $change What changes, and its value
     * @return bool Whether the rule can be saved so
     */
    private function change(array &$rule, array $change): bool {
        [$what, $value] = $change + [1 => null];
        switch ($what) {
            case 'text':
                return true;
            case 'times':
            case 'every':
                $rule[$what] = $value;
                return true;
            case 'law':
                $rule['law'] = !$rule['law'];
                break;
            case 'days':
                foreach ($rule['conditions'] as $i => $condition) {
                    if (in_array($condition[0], ['start', 'away', 'first'])) {
                        $rule['conditions'][$i][1] = max($value, 1);
                        return true;
                    }
                }
                return false;
            case 'clear':
                if ($rule['exceptions']) {
                    $rule['exceptions'] = [];
                } else if (count($rule['conditions']) > 1) {
                    array_pop($rule['conditions']);
                } else {
                    return false;
                }
                break;
            default:
                $used = array_column([...$rule['conditions'], ...$rule['exceptions']], 0);
                if (in_array($value[0], $used)) {
                    return false;
                }
                if ($what === 'swap') {
                    array_shift($rule['conditions']);
                }
                $rule[$what === 'exception' ? 'exceptions' : 'conditions'][] = $value;
        }
        return $rule['conditions'] || $rule['law'];
    }

    // What is so.

    /**
     * Whether a rule is asked of each student, not of the class as a whole.
     *
     * @param array $rule The rule
     * @return bool
     */
    private static function is_personal(array $rule): bool {
        $elements = array_column([...$rule['conditions'], ...$rule['exceptions']], 0);

        return !$elements || array_intersect(self::PERSONAL, $elements);
    }

    /**
     * Whether a rule runs in a course: assigned to it, or to a category in its path.
     *
     * @param int $r Rule
     * @param int $c Course
     * @return bool
     */
    public function applies(int $r, int $c): bool {
        $rule = $this->rules[$r];
        $cat = $this->courses[$c]['cat'];

        return $rule['home'] === $c || in_array($c, $rule['courses'])
            || in_array($cat, $rule['cats']) || ($cat === 1 && in_array(0, $rule['cats']));
    }

    /**
     * Whether an element that only chooses when is true at a moment.
     *
     * @param array $element The element
     * @param int $c Course
     * @param int[] $told Hours of the messages of the rule to the student
     * @param int $at Hour
     * @return bool
     */
    private function is_time(array $element, int $c, array $told, int $at): bool {
        $day = (int) floor($at / self::DAY);
        $weekday = (($day % 7) + 8) % 7;
        $exam = $this->courses[$c]['exam'];

        return match ($element[0]) {
            'weekdays' => in_array($weekday, $element[1]),
            'weekend' => $weekday === 0 || $weekday === 6,
            'dates' => $day >= $element[1] && $day <= $element[2],
            // Some days before an event of the course.
            'exam' => $exam !== null && $at >= $exam - $element[1] * self::DAY && $at <= $exam,
            // Fewer than some times, and the last one at least some days ago.
            'count' => !$told || (count($told) < $element[1] && $at >= max($told) + $element[2] * self::DAY),
        };
    }

    /**
     * Whether what only chooses when lets a rule go out to a student at a moment.
     *
     * @param int $r Rule
     * @param int $c Course
     * @param int $s Student
     * @param int $at Hour
     * @return bool
     */
    private function is_open(int $r, int $c, int $s, int $at): bool {
        foreach (['conditions' => true, 'exceptions' => false] as $list => $wanted) {
            foreach ($this->rules[$r][$list] as $element) {
                if (
                    in_array($element[0], self::WHEN)
                    && $this->is_time($element, $c, $this->sent[$r][$c][$s] ?? [], $at) !== $wanted
                ) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * What an element about a course or a student counts from, when it is true.
     *
     * @param array $element The element
     * @param int $c Course
     * @param int $s Student
     * @param int $at Hour
     * @return array|null When it became true, and when what it is about happened; null while it is not true
     */
    private function since(array $element, int $c, int $s, int $at): ?array {
        $person = $this->people[$c][$s];
        $past = fn(array $hours): ?int => max([self::EVER, ...array_filter($hours, fn($hour) => $hour <= $at)]) ?: 0;
        $from = match ($element[0]) {
            'start' => $this->courses[$c]['start'],
            'away' => $person['visits'] ? $past($person['visits']) : null,
            'first' => $person['first'],
            'news' => $this->courses[$c]['news'] ? $past($this->courses[$c]['news']) : null,
            default => $person[$element[0]],
        };
        if ($from === null || $from <= self::EVER) {
            return null;
        }
        $true = $from + self::DAY * ($element[1] ?? 0);

        return $true <= $at ? [$true, $from] : null;
    }

    /**
     * What makes a rule due for a student at a moment, days of the calendar aside.
     *
     * @param int $r Rule
     * @param int $c Course
     * @param int $s Student
     * @param int $at Hour
     * @return array|null When it fell due (null for a rule with nothing to tell when), when the student did the latest thing it
     *                    is about, when anybody did, and what only the course says; null when it is not due, or not for them
     */
    private function due(int $r, int $c, int $s, int $at): ?array {
        $rule = $this->rules[$r];
        $due = ['at' => null, 'act' => null, 'earliest' => null, 'other' => null];
        if ($rule['law'] && !$this->law[$s]['on']) {
            return null;
        }
        foreach ($rule['exceptions'] as $element) {
            if (!in_array($element[0], self::WHEN) && $this->since($element, $c, $s, $at)) {
                return null;
            }
        }
        foreach ($rule['conditions'] as $element) {
            if (in_array($element[0], self::WHEN)) {
                continue;
            }
            if (!$since = $this->since($element, $c, $s, $at)) {
                return null;
            }
            if ($element[0] === 'news' && $since[1] <= max([self::EVER, ...($this->sent[$r][$c][$s] ?? [])])) {
                return null;
            }
            $due['at'] = max($due['at'] ?? self::EVER, $since[0]);
            if (in_array($element[0], self::ACTS)) {
                $due['act'] = max($due['act'] ?? self::EVER, $since[1]);
            }
            if ($element[0] !== 'start') {
                $due['earliest'] = min($due['earliest'] ?? PHP_INT_MAX, $since[1]);
            }
            if (in_array($element[0], ['news', 'grouped', 'graded'])) {
                $due['other'] = max($due['other'] ?? self::EVER, $since[1]);
            }
        }
        return $due;
    }

    /**
     * Whether a course is under way for a student.
     *
     * Without an end date it is for as long as a course of the site lasts, and after that for who is seen there.
     *
     * @param int $c Course
     * @param int $s Student
     * @param int $at Hour
     * @return bool
     */
    private function is_under_way(int $c, int $s, int $at): bool {
        $course = $this->courses[$c];
        if ($course['end'] !== null || $at < $course['start'] + self::LASTS) {
            return $course['start'] <= $at && $at <= ($course['end'] ?? $at);
        }
        $person = $this->people[$c][$s];

        return $at - max([self::EVER, (int) $person['from'], ...$person['visits']]) <= self::WEEK;
    }

    // The promises.

    /**
     * Why a message may not go out, if it may not.
     *
     * @param int $r Rule
     * @param int $c Course
     * @param int $s Student it is about
     * @param int $at Hour
     * @return string|null The promise it breaks
     */
    public function refuses(int $r, int $c, int $s, int $at): ?string {
        $rule = $this->rules[$r];
        $course = $this->courses[$c];
        $person = $this->people[$c][$s];
        if (!$rule['active'] || !$this->applies($r, $c) || !$course['visible'] || !$person['active']) {
            return 'R1 who';
        }
        $due = $this->due($r, $c, $s, $at);
        if (!$due || !$this->is_open($r, $c, $s, $at)) {
            return 'R1 not due or not for them';
        }

        $told = $this->sent[$r][$c][$s] ?? [];
        if (count($told) >= $rule['times'] || ($told && $at - max($told) < $rule['every'] * self::DAY)) {
            return 'R4 often';
        }
        if (isset($rule['over'][$c][$s])) {
            return 'R5 finished with them';
        }

        // The rule goes on for whom it began for, the student or the class.
        $personal = self::is_personal($rule);
        $before = array_merge($told, $personal ? [] : array_filter(
            array_merge([], ...array_values($this->sent[$r][$c] ?? [])),
            fn(int $hour): bool => $hour >= ($rule['shared'] ?? self::EVER)
        ));
        $next = $before ? max($before) + $rule['every'] * self::DAY : null;
        $fell = max($due['at'] ?? self::EVER, $next ?? self::EVER);

        $saved = $rule['saved'][$c] ?? null;
        $over = $course['end'] !== null && $at > $course['end'];
        if ($over) {
            $theirs = $due['act'] !== null && ($due['act'] > $course['end'] || $fell <= $course['end']);
            $savedafter = $saved !== null && $saved > $course['end'] && ($due['other'] ?? self::EVER) <= $saved;
            if (!$theirs && !$savedafter) {
                return 'R2 over';
            }
        }
        $recent = fn(?int $hour): bool => $hour !== null && $at - $hour <= self::WEEK;
        $underway = $this->is_under_way($c, $s, $at);
        // Until a week ago no day was one of the rule's: it was not late, it had to wait.
        $waited = function (?int $from) use ($r, $c, $s, $at): bool {
            for ($hour = $from ?? $at; $hour < $at - self::WEEK; $hour += self::DAY - ((($hour % 24) + 24) % 24)) {
                if ($this->is_open($r, $c, $s, $hour)) {
                    return false;
                }
            }
            return $from !== null;
        };
        $seen = $at - max([self::EVER, (int) $person['from'], ...$person['visits']]) <= self::WEEK;
        $allowed = $recent($saved) || $recent($fell > self::EVER ? $fell : null)
            || ($before && $course['start'] <= $at && ($course['end'] !== null || $seen))
            || ($due['at'] === null && $underway)
            || ($underway && $fell > self::EVER && $waited($fell))
            || ($course['start'] <= $at && (!$over || $savedafter) && $waited($saved))
            // Somebody who joins late has a week from then, or from the first of the rule's days after it.
            || ($due['act'] === null && !$told && !$over
                && ($recent($person['from']) || ($underway && $waited($person['from']))));

        return $allowed ? null : ($due['act'] === null && $due['at'] !== null ? 'R3 old' : 'R5 quiet');
    }

    /**
     * Whether a rule for the whole class tells one student again, alone, what the class was not told again.
     *
     * Somebody who has been there since it first went out, and whom it still reaches, was not told since the student was: it
     * has not gone out for the class meanwhile. New content is something else each time, and a rule that once was each
     * student's goes on for each.
     *
     * @param int $r Rule
     * @param int $c Course
     * @param int $s Student it is about
     * @param int[] $now The students the rule writes to in this hour
     * @return bool
     */
    public function tells_again(int $r, int $c, int $s, array $now): bool {
        $rule = $this->rules[$r];
        $sent = $this->sent[$r][$c] ?? [];
        if (
            empty($sent[$s]) || self::is_personal($rule) || isset($rule['shared']) || ($this->spec['upgrade'] && $rule['law'])
            || in_array('news', array_column($rule['conditions'], 0))
        ) {
            return false;
        }
        $first = min(array_merge([], ...array_values($sent)));
        $last = max($sent[$s]);
        foreach ($this->people[$c] as $of => $person) {
            if (
                !empty($sent[$of]) && !in_array($of, $now) && max($sent[$of]) <= $last
                && $person['active'] && $person['from'] <= $first && max($person['changed'], $this->law[$of]['changed']) < $last
                && (!$rule['law'] || $this->law[$of]['on'])
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whom a rule should have written to by now, in the cases that leave no doubt.
     *
     * Everything the rule depends on has been as it is since before it fell due, and the cron has run all along.
     *
     * @param int $at Hour
     * @return array Each: rule, course, student, the promise
     */
    public function owes(int $at): array {
        $owed = [];
        foreach ($this->rules as $r => $rule) {
            foreach ($this->courses as $c => $course) {
                if (
                    !$rule['active'] || !isset($rule['ready']) || $this->cron === null || !$course['visible']
                    || !$this->applies($r, $c) || $at > ($course['end'] ?? $at)
                ) {
                    continue;
                }
                $steady = max($rule['changed'], $rule['told'][$c] ?? self::EVER, $course['changed'], $this->cron);
                foreach (array_keys($this->people[$c]) as $s) {
                    if ($this->people[$c][$s]['active'] && ($why = $this->owes_student($r, $c, $s, $at, $steady))) {
                        $owed[] = [$r, $c, $s, $why];
                    }
                }
            }
        }
        return $owed;
    }

    /**
     * Whom a rule has forgotten: it never wrote to them, and for more than a day nothing has kept it from them.
     *
     * Of a rule for the whole class, only by a save in the course since it last went out there: else who it left out is told
     * with the class. A rule with nothing to tell since when wakes nobody, nor does one that only counts, and new content has
     * to be some the rule heard of.
     *
     * @param int $at Hour, asked every few hours
     * @return array Each: rule, course, student, the promise
     */
    public function forgets(int $at): array {
        $forgotten = [];
        foreach ($this->rules as $r => $rule) {
            foreach (array_keys($this->courses) as $c) {
                $sent = array_merge([], ...array_values($this->sent[$r][$c] ?? []));
                $asked = self::is_personal($rule)
                    ? !in_array('count', array_column($rule['conditions'], 0))
                    : $sent && ($rule['saved'][$c] ?? self::EVER) > max($sent);
                $asked = $asked && (!in_array('news', array_column($rule['conditions'], 0))
                    || ($this->heard[$r][$c] ?? null) === max([self::EVER, ...$this->courses[$c]['news']]));
                foreach ($this->people[$c] as $s => $person) {
                    if (
                        !$asked || !isset($rule['ready']) || $this->cron === null || !empty($this->sent[$r][$c][$s])
                        || isset($person['back']) || $this->refuses($r, $c, $s, $at) !== null
                        || $this->due($r, $c, $s, $at)['at'] === null
                    ) {
                        unset($this->free[$r][$c][$s]);
                        continue;
                    }
                    $this->free[$r][$c][$s] ??= $at;
                    if ($at - $this->free[$r][$c][$s] >= 30) {
                        $forgotten[] = [$r, $c, $s, 'R6 forgotten'];
                    }
                }
            }
        }

        return $forgotten;
    }

    /**
     * Whether a rule should have written to a student by now ({@see self::owes()}).
     *
     * @param int $r Rule
     * @param int $c Course
     * @param int $s Student
     * @param int $at Hour
     * @param int $steady Since when the rule and the course are as they are
     * @return string|null The promise
     */
    private function owes_student(int $r, int $c, int $s, int $at, int $steady): ?string {
        $rule = $this->rules[$r];
        $person = $this->people[$c][$s];
        $told = $this->sent[$r][$c][$s] ?? [];
        $due = $this->due($r, $c, $s, $at);
        if (!$due || count($told) >= $rule['times'] || isset($rule['over'][$c][$s])) {
            return null;
        }
        $changed = max($person['changed'], $this->law[$s]['changed']);
        $steadyall = max($steady, $changed);
        $in = fn(int $from, int $hours): bool => $at - $from >= $hours && $at - $from < $hours + 6;
        // The first moment the calendar lets it out, and that it still was due then.
        $out = function (int $from) use ($r, $c, $s): ?int {
            for ($hour = $from; $hour < $from + 40 * self::DAY; $hour += self::DAY - ((($hour % 24) + 24) % 24)) {
                if ($this->is_open($r, $c, $s, $hour)) {
                    return $this->due($r, $c, $s, $hour) ? $hour : null;
                }
            }
            return null;
        };
        $calendar = (bool) array_intersect(self::WHEN, array_column([...$rule['conditions'], ...$rule['exceptions']], 0));

        if ($told) {
            $first = min(array_merge([], ...array_values($this->sent[$r][$c])));
            // Who came after it first went out is told apart from the class, which goes on without them.
            $class = array_filter(
                $this->sent[$r][$c],
                fn(int $of): bool => $of === $s || (!self::is_personal($rule) && $this->people[$c][$of]['from'] <= $first),
                ARRAY_FILTER_USE_KEY
            );
            if ($steadyall >= max($told) || max(array_merge([], ...$class)) !== max($told) || $person['from'] > $first) {
                return null;
            }
            if (!self::is_personal($rule) && $changed > ($due['at'] ?? self::EVER)) {
                // They were away when it first went out for the course, and have the rest of it.
                return null;
            }
            $next = $out(max(max($told) + $rule['every'] * self::DAY, $due['at'] ?? self::EVER));

            // Held for long, it is for a course under way, and goes on when the course begins.
            return $next !== null && $next >= $this->courses[$c]['start'] && $in($next, $calendar ? 26 : 3)
                ? 'R6 repetition' : null;
        }

        $about = $due['earliest'] !== null;
        $course = array_merge([], ...array_values($this->sent[$r][$c] ?? []));
        if (!$about && $due['at'] !== null && $course && min($course) < $person['from']) {
            // Came late.
            $next = $out($person['from']);

            return $steady < $person['from'] && $changed <= $person['from'] && $next !== null && $in($next, $calendar ? 26 : 3)
                && (!$calendar || $this->is_open($r, $c, $s, $next + 23)) ? 'R6 joined late' : null;
        }
        $refused = $rule['law'] && $this->law[$s]['changed'] > $person['from'];
        if ($course && !self::is_personal($rule) && ($person['from'] < min($course) || $refused)) {
            // It had left them out, or did when they joined: when it next goes out for the course they are told with it.
            return null;
        }
        if ($due['at'] === null) {
            // Nothing to go by but the course.
            $from = $out(max($steadyall, $this->courses[$c]['start']));
            $undated = $this->courses[$c]['end'] === null && $at >= $this->courses[$c]['start'] + self::LASTS;

            return !$undated && $from !== null && $in($from, 26) && $this->is_open($r, $c, $s, $from + 25)
                ? 'R6 restriction' : null;
        }
        $next = $out($due['at']);
        $ready = $about ? $due['earliest'] - 1 : $due['at'] - 26;

        return $next !== null && $steadyall <= $ready && $in($next, 26) && $next - $due['at'] <= self::WEEK - 26
            && ($calendar ? $this->is_open($r, $c, $s, $next + 23) : true) ? 'R6 due' : null;
    }

    // What the version before the upgrade had done.

    /**
     * What the rules had sent and left scheduled when the site upgraded, as the version before would have it.
     *
     * It remembers the messages, and says which rows to write: counts, triggers and events by rule, course and user (null for
     * the course as a whole).
     *
     * @return array Each: rule, course, student or null, times fired, last firing, next trigger or null, news recorded or null
     */
    public function past(): array {
        $rows = [];
        $until = -max(1, $this->spec['stopped'] * self::DAY);
        foreach ($this->rules as $r => $rule) {
            $elements = array_column([...$rule['conditions'], ...$rule['exceptions']], 0);
            $personal = array_intersect(self::PERSONAL, $elements);
            $about = array_intersect(self::PERSONAL, array_column($rule['conditions'], 0));
            foreach (array_keys($this->courses) as $c) {
                if (!$this->applies($r, $c)) {
                    continue;
                }
                $students = array_filter($this->people[$c], fn(array $person): bool => $person['active']);
                $news = $this->courses[$c]['news'] ? max($this->courses[$c]['news']) : self::EVER;
                $news = in_array('news', $elements) && $news >= $rule['made'] ? $news : null;
                $firings = [];
                foreach (array_keys($students) as $s) {
                    $firings[$s] = $this->past_firings($r, $c, $s, $until, (bool) $about, $news);
                    if (!$firings[$s] || $this->spec['stopped']) {
                        // Not scheduled by the version before, or not in time: nothing to be sure of.
                        $this->rules[$r]['told'][$c] = 0;
                    }
                }
                $firings = array_filter($firings);
                foreach ($firings as $s => [$hours]) {
                    $this->sent[$r][$c][$s] = $hours;
                }
                if ($personal || $rule['law']) {
                    foreach ($firings as $s => [$hours, $next]) {
                        $rows[] = [$r, $c, $s, count($hours), $hours ? max($hours) : null, $next, $news];
                    }
                } else if ($firings) {
                    [$hours, $next] = reset($firings);
                    $rows[] = [$r, $c, null, count($hours), $hours ? max($hours) : null, $next, $news];
                }
            }
        }
        return $rows;
    }

    /**
     * When the version before had written to a student, and when it would next look.
     *
     * @param int $r Rule
     * @param int $c Course
     * @param int $s Student
     * @param int $until The last hour its cron ran
     * @param bool $about Whether the rule is about what the student does
     * @param int|null $news The content it had recorded
     * @return array|null The hours, and the next trigger or null; null where the rule was not scheduled
     */
    private function past_firings(int $r, int $c, int $s, int $until, bool $about, ?int $news): ?array {
        $rule = $this->rules[$r];
        $made = $rule['made'];
        $due = $made;
        foreach ($rule['conditions'] as $element) {
            if (in_array($element[0], self::WHEN)) {
                continue;
            }
            if ($element[0] === 'news') {
                if ($news === null) {
                    return null;
                }
                $due = max($due, $news);
                continue;
            }
            $since = $this->since($element, $c, $s, self::LENGTH * 10);
            if (!$since || ($rule['home'] === 'site' && ($about ? $since[1] : $since[0]) < $made)) {
                return null;
            }
            $due = max($due, $since[0]);
        }
        if ($rule['law'] && !$this->law[$s]['on']) {
            return null;
        }
        $due = max($due, $this->people[$c][$s]['from']);
        $hours = [];
        for ($i = 0; $i < 400 && !$this->is_open($r, $c, $s, $due); $i++) {
            $due += self::DAY;
        }
        while ($due <= $until && count($hours) < $rule['times'] && $i < 400) {
            foreach ($rule['exceptions'] as $element) {
                if (!in_array($element[0], self::WHEN) && $this->since($element, $c, $s, $due)) {
                    return [$hours, $due];
                }
            }
            $hours[] = $due;
            // What the rule asks of its own messages is read from here.
            $this->sent[$r][$c][$s] = $hours;
            $due += $rule['every'] * self::DAY;
            if ($news !== null) {
                break;
            }
            for (; $i < 400 && !$this->is_open($r, $c, $s, $due); $i++) {
                $due += self::DAY;
            }
        }
        return [$hours, $due];
    }
}
