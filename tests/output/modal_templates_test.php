<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_notificationsagent\output;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Checks that no template hands user text to a string helper, and that the rule modals print their question as text.
 *
 * Core's `{{#str}}` helper decodes a JSON argument (`\u003c` becomes `<`) and inserts the string it
 * returns as HTML, in the JavaScript renderer and in the PHP one alike, so a rule title in that
 * argument was markup in the administrator's modal. The modules build the question with
 * `getString()` and the templates print it with a double stash. A fixture must hold the escapes
 * themselves: a title with a plain `<` is escaped before the helper sees it.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversNothing]
final class modal_templates_test extends \advanced_testcase {
    /** @var string The title of a rule as a teacher can save it: JSON escapes pass every PARAM_TEXT clean. */
    private const ENCODED_TITLE = '\u003cimg src\u003dx onerror\u003dalert(1)\u003e';

    /**
     * Every template of the plugin and of its subplugins, by glob, so a new one is checked the day it is added.
     *
     * @return array Template path relative to the plugin root => [path].
     */
    public static function template_provider(): array {
        $root = dirname(__DIR__, 2);
        $paths = array_merge(
            glob($root . '/templates/{,*/}*.mustache', GLOB_BRACE),
            glob($root . '/{condition,action}/*/templates/{,*/}*.mustache', GLOB_BRACE)
        );
        $cases = [];
        foreach ($paths as $path) {
            $relative = substr($path, strlen($root) + 1);
            $cases[$relative] = [$relative];
        }
        return $cases;
    }

    /**
     * No `{{#str}}` or `{{#cleanstr}}` argument carries a variable.
     *
     * @param string $relative Template path relative to the plugin root.
     * @return void
     */
    #[DataProvider('template_provider')]
    public function test_no_string_helper_takes_a_variable(string $relative): void {
        $source = file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
        preg_match_all('~\{\{#(str|cleanstr)\}\}(.*?)\{\{/\1\}\}~s', $source, $matches);
        foreach ($matches[2] as $argument) {
            $this->assertStringNotContainsString('{{', $argument, "$relative: a string helper argument holds a variable");
        }
    }

    /**
     * The templates of the five rule modals, with the question the module builds for each.
     *
     * @return array Template name => [template, string key].
     */
    public static function modal_provider(): array {
        return [
            'delete' => ['local_notificationsagent/modal/delete', 'deletecontent_nocontext'],
            'share' => ['local_notificationsagent/modal/share', 'sharecontent'],
            'shareall' => ['local_notificationsagent/modal/shareall', 'shareallcontent'],
            'unshareall' => ['local_notificationsagent/modal/unshareall', 'unshareallcontent'],
            'update_status' => ['local_notificationsagent/modal/update_status', 'status_pausecontent'],
        ];
    }

    /**
     * A modal prints the question as text: a title holding markup, encoded or not, stays text.
     *
     * @param string $template The template name.
     * @param string $key The lang string the module builds the question from.
     * @return void
     */
    #[DataProvider('modal_provider')]
    public function test_modal_prints_question_as_text(string $template, string $key): void {
        global $OUTPUT;

        $a = (object) ['title' => '<b>Weekly</b> & ' . self::ENCODED_TITLE, 'type' => 'rule'];
        $body = get_string($key, 'local_notificationsagent', $a);
        $rule = ['id' => 7, 'title' => $a->title, 'type' => $a->type, 'body' => $body,
            'shared' => 0, 'status' => 0, 'hascontext' => false];
        $html = $OUTPUT->render_from_template($template, ['rule' => $rule]);

        // The control: the question is printed, its markup escaped once.
        $this->assertStringContainsString(s($body), $html);
        $this->assertStringContainsString('&lt;b&gt;Weekly&lt;/b&gt; &amp; ', $html);
        // The refusal: nothing of the title became an element.
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('<img', $html);
    }
}
