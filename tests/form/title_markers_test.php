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
 * Tests of how the rule editor shows the markers of subplugin titles.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent\form;

use local_notificationsagent\helper\test\phpunitutil;
use local_notificationsagent\notificationplugin;
use local_notificationsagent\rule;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The rule editor names each blank of a subplugin title after the field that fills it, takes the markers out of the
 * field labels, and lists the subplugins with plain blanks.
 */
#[CoversClass(notificationplugin::class)]
#[CoversClass(content::class)]
#[CoversClass(editrule_form::class)]
#[Group('notificationsagent')]
final class title_markers_test extends \advanced_testcase {
    /**
     * Labels with a marker, and the label shown once it is taken out.
     *
     * @return array List of [label, expected].
     */
    public static function labels(): array {
        return [
            'marker before a colon' => ['Activity [AAAA]:', 'Activity:'],
            'marker at the end' => ['Thread [FFFF]', 'Thread'],
            'marker at the start' => ['[N] times:', 'times:'],
            'no marker' => ['Start date', 'Start date'],
        ];
    }

    /**
     * A label loses its marker and the space before it.
     *
     * @param string $label Label with a marker.
     * @param string $expected Label without it.
     */
    #[DataProvider('labels')]
    public function test_strip_title_markers(string $label, string $expected): void {
        $this->assertSame($expected, notificationplugin::strip_title_markers($label));
    }

    /**
     * A title in the list of subplugins shows a blank for each marker.
     */
    public function test_blank_title_markers(): void {
        $this->assertSame(
            '… has passed since the beginning of the activity ….',
            notificationplugin::blank_title_markers('[TTTT] has passed since the beginning of the activity [AAAA].')
        );
    }

    /**
     * Build the rule form of a course, as editrule.php does.
     *
     * @param \stdClass $course Course of the rule.
     * @return array [rule record, the MoodleQuickForm].
     */
    private function build_form(\stdClass $course): array {
        $rule = new rule();
        $form = new editrule_form(new \moodle_url('/'), [
            'rule' => $rule->to_record(),
            'timesfired' => rule::MINIMUM_EXECUTION,
            'courseid' => $course->id,
            'getaction' => 'add',
        ]);
        // The tab content, with the lists subplugins are added from, is built once the data is in.
        $form->definition_after_data();
        return [$rule->to_record(), phpunitutil::get_property($form, '_form')];
    }

    /**
     * Adding an action names the title's blanks after its fields and leaves the other fields of the form alone.
     */
    public function test_added_subplugin_names_its_blanks(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [$rulerecord, $mform] = $this->build_form($course);
        // A field of another element that carries a marker keeps it: only the subplugin's own fields are read.
        $mform->addElement('static', 'other_label', 'Other [AAAA]:');

        $this->assertTrue(content::get_plugin_ui(
            'new1',
            $rulerecord,
            $mform,
            $course->id,
            'messageagent',
            notificationplugin::TYPE_ACTION
        ));

        $titles = '';
        $labels = [];
        foreach ($mform->_elements as $element) {
            if ($element->getType() === 'html' && strpos($element->toHtml(), 'remove-action-span') !== false) {
                $titles .= $element->toHtml();
            }
            if (strpos((string) $element->getName(), 'new1_messageagent_') === 0) {
                $labels[] = $element->getLabel();
            }
        }

        $this->assertStringContainsString('data-label="Title">Title</span>', $titles);
        $this->assertStringContainsString('data-label="Message">Message</span>', $titles);
        $this->assertDoesNotMatchRegularExpression(notificationplugin::TITLE_MARKER_PATTERN, $titles);
        $this->assertContains('Title:', $labels);
        $this->assertContains('Message', $labels);
        foreach ($labels as $label) {
            $this->assertDoesNotMatchRegularExpression(notificationplugin::TITLE_MARKER_PATTERN, (string) $label);
        }
        $this->assertSame('Other [AAAA]:', $mform->getElement('other_label')->getLabel());
        // The page shows the title's value in its blank; the message is an editor, whose text it cannot read.
        $this->assertStringContainsString('data-fields="new1_messageagent_title" data-label="Title"', $titles);
        $this->assertStringContainsString('data-fields="" data-label="Message"', $titles);
    }

    /**
     * A blank filled by a group of inputs, the days, hours and minutes of a time, names each of them.
     */
    public function test_time_blank_names_its_inputs(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [$rulerecord, $mform] = $this->build_form($course);

        $this->assertTrue(content::get_plugin_ui(
            'new2',
            $rulerecord,
            $mform,
            $course->id,
            'sessionstart',
            notificationplugin::TYPE_CONDITION
        ));

        $titles = '';
        foreach ($mform->_elements as $element) {
            if ($element->getType() === 'html' && strpos($element->toHtml(), 'remove-condition-span') !== false) {
                $titles .= $element->toHtml();
            }
        }
        $this->assertStringContainsString(
            'data-fields="new2_sessionstart_days new2_sessionstart_hours new2_sessionstart_minutes" data-label="Time"',
            $titles
        );
    }

    /**
     * The lists a condition, an exception or an action is added from show no marker.
     */
    public function test_add_lists_show_blanks(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        [, $mform] = $this->build_form($course);

        $examples = [
            notificationplugin::TYPE_CONDITION => '… has passed since the user last session in the course.',
            notificationplugin::TYPE_EXCEPTION => '… has passed since the user last session in the course.',
            notificationplugin::TYPE_ACTION => 'Send notification to user … with title … and message …',
        ];
        foreach ($examples as $type => $example) {
            $select = null;
            foreach ($mform->getElement('new' . $type . '_group')->getElements() as $element) {
                if ($element->getType() === 'select') {
                    $select = $element;
                }
            }
            $this->assertNotNull($select, $type);
            $texts = array_column($select->_options, 'text');
            $this->assertContains($example, $texts, $type);
            foreach ($texts as $text) {
                $this->assertDoesNotMatchRegularExpression(notificationplugin::TITLE_MARKER_PATTERN, $text, $type);
            }
        }
    }
}
