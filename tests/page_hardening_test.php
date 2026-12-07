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
 * Refusals of the plugin's own pages, templates, capability definitions and modals, each beside its control.
 *
 * @package    local_notificationsagent
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_notificationsagent;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Templates escape what users write, the JavaScript modals take titles as text, the capabilities carry their
 * risks, and the entry scripts refuse what is outside their own vocabulary.
 */
#[CoversNothing]
#[Group('notificationsagent')]
final class page_hardening_test extends \advanced_testcase {
    /**
     * The triple-stash expressions each template may keep: HTML the plugin built through format_text() or a
     * renderer. Every other value goes through a double stash.
     */
    private const TRIPLE_STASH_ALLOWED = [
        'assign.mustache' => ['name'],
        'index.mustache' => ['name', 'output_categoriescourses'],
        'editrule/placeholders.mustache' => ['name'],
        'editrule/subplugin_title.mustache' => ['title'],
        'editrule/tabnav.mustache' => ['label'],
        'assign/category_item.mustache' => ['name'],
    ];

    /**
     * Every template of the plugin, relative to templates/.
     *
     * @return array List of [relative path].
     */
    public static function templates(): array {
        $root = dirname(__DIR__) . '/templates';
        $cases = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'mustache') {
                $relative = substr($file->getPathname(), strlen($root) + 1);
                $cases[$relative] = [$relative];
            }
        }

        return $cases;
    }

    /**
     * A template prints raw HTML only for the expressions listed above, so a new scalar cannot slip into an
     * attribute unescaped.
     *
     * @param string $relative Template path under templates/.
     */
    #[DataProvider('templates')]
    public function test_templates_triple_stash_only_the_allowed_expressions(string $relative): void {
        $source = (string) file_get_contents(dirname(__DIR__) . '/templates/' . $relative);
        // The docblock comment is not rendered.
        $source = preg_replace('/\{\{!.*?\}\}/s', '', $source);
        preg_match_all('/\{\{\{\s*([^}\s]+)\s*\}\}\}/', $source, $matches);

        $this->assertSame([], array_values(array_diff(
            $matches[1],
            self::TRIPLE_STASH_ALLOWED[$relative] ?? []
        )), $relative);
    }

    /**
     * Control of the scan: the allow-list is not empty for the two list templates, so the scan reads them.
     */
    public function test_triple_stash_scan_sees_the_expressions_it_allows(): void {
        $source = (string) file_get_contents(dirname(__DIR__) . '/templates/index.mustache');
        $this->assertStringContainsString('{{{ name }}}', $source);
        $this->assertStringContainsString('{{{ output_categoriescourses }}}', $source);
    }

    /**
     * The card list renders the shared-by text of a rule into an attribute: a payload that closes the
     * attribute stays text, with no handler attribute on any element.
     */
    public function test_index_template_escapes_the_type_label_in_attributes(): void {
        global $PAGE;

        $this->resetAfterTest();
        $this->setAdminUser();
        $PAGE->set_url('/');

        $render = function (string $typelang): \DOMDocument {
            global $OUTPUT;
            $html = $OUTPUT->render_from_template('local_notificationsagent/index', [
                'courseid' => 1,
                'iscontextsite' => true,
                'url' => ['newrule' => '/n', 'addrule' => '/a', 'addtemplate' => '/t', 'reporturl' => '/r'],
                'capabilities' => ['import' => true, 'create' => true, 'report' => true],
                'rulecontent' => [[
                    'id' => 7, 'name' => 'Rule', 'owner' => 'Owner', 'status' => 0, 'status_lang' => 'Active',
                    'type' => 1, 'isrule' => true, 'forced' => 1, 'validation' => true, 'shared' => 0,
                    'canshare' => true, 'candelete' => true, 'isallshared' => false, 'type_lang' => $typelang,
                    'editurl' => '/e?a=1&b=2', 'reporturl' => '/r', 'exporturl' => '/x',
                    'capabilities' => [
                        'edit' => true, 'delete' => true, 'unshareall' => true, 'shareall' => true, 'export' => true,
                    ],
                ]],
            ]);
            $document = new \DOMDocument();
            libxml_use_internal_errors(true);
            $document->loadHTML('<div>' . $html . '</div>');
            libxml_clear_errors();

            return $document;
        };
        $attributes = static function (\DOMDocument $document): array {
            $names = [];
            foreach ($document->getElementsByTagName('*') as $element) {
                foreach ($element->attributes as $attribute) {
                    $names[] = $attribute->name;
                }
            }

            return $names;
        };

        $payload = 'Shared by x" onmouseover="alert(1)" style="position:fixed;inset:0';
        $hostile = $render($payload);
        $this->assertNotContains('onmouseover', $attributes($hostile));
        $this->assertNotContains('style', array_diff($attributes($hostile), $attributes($render('Shared by x'))));
        $carriers = array_filter(
            iterator_to_array($hostile->getElementsByTagName('a')),
            static fn(\DOMElement $a): bool => $a->getAttribute('data-type') === $payload
        );
        $this->assertNotEmpty($carriers, 'The label reaches the data-type attribute as text.');

        // Control: a plain label renders the same attribute and the page links keep their separators.
        $plain = $render('Shared by x');
        $this->assertNotContains('onmouseover', $attributes($plain));
        $urls = array_map(
            static fn(\DOMElement $a): string => $a->getAttribute('href'),
            iterator_to_array($plain->getElementsByTagName('a'))
        );
        $this->assertContains('/e?a=1&b=2', $urls);
    }

    /**
     * The modals that carry a rule's title set it as text: no title is handed to create() and no
     * module sets one as HTML.
     */
    public function test_rule_modals_set_the_title_as_text(): void {
        $files = glob(dirname(__DIR__) . '/amd/src/rule/*.js');
        $this->assertNotEmpty($files);
        $checked = 0;
        foreach ($files as $file) {
            $name = basename($file);
            $source = (string) file_get_contents($file);
            $this->assertStringNotContainsString('setTitle(', $source, $name);
            if (!str_contains($source, 'SaveCancelModal.create(')) {
                continue;
            }
            $checked++;
            if ($name === 'import.js') {
                // Its title is a language string of the plugin, not a rule's text.
                continue;
            }
            $this->assertSame(0, preg_match("/title:\\s*+(?!'')/", $source), $name . ' hands a title to create()');
            $this->assertStringContainsString('modal.getTitle().text(', $source, $name);
        }
        $this->assertGreaterThanOrEqual(5, $checked);
    }

    /**
     * Capability definitions: the senders carry the spam risk, the exports and the report the personal
     * data risk, the delete the data loss risk.
     */
    public function test_capabilities_declare_their_risks(): void {
        $read = static function (string $file): array {
            $capabilities = [];
            require($file);

            return $capabilities;
        };
        $root = dirname(__DIR__);
        $own = $read($root . '/db/access.php');
        $this->assertSame(RISK_PERSONAL, $own['local/notificationsagent:exportrule']['riskbitmask']);
        $this->assertSame(RISK_PERSONAL, $own['local/notificationsagent:viewassistantreport']['riskbitmask']);
        $this->assertSame(RISK_DATALOSS, $own['local/notificationsagent:deleterule']['riskbitmask']);

        $senders = [
            'bootstrapnotifications', 'forummessage', 'messageagent', 'privateforummessage', 'usermessageagent',
        ];
        foreach ($senders as $sender) {
            $caps = $read($root . '/action/' . $sender . '/db/access.php');
            $this->assertSame(
                RISK_SPAM,
                $caps['notificationsaction/' . $sender . ':' . $sender]['riskbitmask'],
                $sender
            );
        }

        // Control: a capability that reads or edits nothing of that kind declares no risk.
        $this->assertArrayNotHasKey('riskbitmask', $own['local/notificationsagent:checkrulecontext']);
    }

    /**
     * Runs an entry script of the plugin in this process, with its request parameters.
     *
     * @param string $script File name under the plugin root.
     * @param array $params Request parameters.
     * @return string What the script printed.
     */
    private function run_script(string $script, array $params): string {
        // The scripts read these as their top-level globals.
        global $CFG, $DB, $PAGE, $OUTPUT, $COURSE, $USER, $SITE, $SESSION;

        $_GET = $params;
        $_POST = isset($params['sesskey']) ? ['sesskey' => $params['sesskey']] : [];
        $PAGE = new \moodle_page();
        $OUTPUT = new \bootstrap_renderer();
        $previous = set_error_handler(static function (int $errno, string $errstr, ...$rest) use (&$previous): bool {
            if (str_starts_with($errstr, 'Cannot modify header information')) {
                return true;
            }
            return $previous ? (bool) $previous($errno, $errstr, ...$rest) : false;
        });
        ob_start();
        try {
            require($CFG->dirroot . '/local/notificationsagent/' . $script);
        } finally {
            $output = ob_get_clean();
            restore_error_handler();
            $_GET = [];
            $_POST = [];
        }

        return (string) $output;
    }

    /**
     * The moodle_exception code a script stopped with, null when it ended normally.
     *
     * @param string $script File name under the plugin root.
     * @param array $params Request parameters.
     * @return string|null
     */
    private function script_error(string $script, array $params): ?string {
        try {
            $this->run_script($script, $params);
        } catch (\moodle_exception $e) {
            return $e->errorcode;
        }

        return null;
    }

    /**
     * The site administrator's plugin manager changes the state of the plugin types of the plugin only: a
     * subtype of another plugin type is refused before anything is changed.
     */
    public function test_adminmanageplugins_refuses_subtypes_of_other_plugin_types(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $enabled = static fn(): bool => isset(\core_plugin_manager::instance()->get_enabled_plugins('enrol')['manual']);
        $this->assertTrue($enabled());

        $params = ['subtype' => 'enrol', 'action' => 'hide', 'plugin' => 'manual', 'sesskey' => sesskey()];
        $this->assertSame('invalidparameter', $this->script_error('adminmanageplugins.php', $params));
        $this->assertTrue($enabled());

        // Control: the plugin's own subtype takes the same request.
        $own = ['subtype' => 'notificationsaction', 'action' => 'hide', 'plugin' => 'messageagent', 'sesskey' => sesskey()];
        $this->assertNull($this->script_error('adminmanageplugins.php', $own));
        $this->assertFalse(isset(\core_plugin_manager::instance()->get_enabled_plugins('notificationsaction')['messageagent']));
    }

    /**
     * An upload that did not complete has no readable temporary file: the page answers with the
     * "no file" error instead of failing on it, and a complete upload that is not a rule is told apart.
     */
    public function test_importrule_reads_only_a_complete_upload(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $params = ['courseid' => $course->id, 'sesskey' => sesskey()];
        $messages = static fn(): array => array_map(
            static fn($notification): string => $notification->get_message(),
            \core\notification::fetch()
        );

        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_TMP_DIR] as $error) {
            $_FILES = ['userfile' => ['name' => 'a.json', 'tmp_name' => '', 'error' => $error, 'size' => 0, 'type' => '']];
            $this->assertSame('redirecterrordetected', $this->script_error('importrule.php', $params), (string) $error);
            $this->assertSame([get_string('no_file_selected', 'local_notificationsagent')], $messages(), (string) $error);
        }

        // Control: a complete upload is read, and what is not a rule is answered as such.
        $temp = make_request_directory() . '/not.json';
        file_put_contents($temp, 'not json');
        $_FILES = ['userfile' => ['name' => 'a.json', 'tmp_name' => $temp, 'error' => UPLOAD_ERR_OK, 'size' => 8, 'type' => '']];
        $this->assertSame('redirecterrordetected', $this->script_error('importrule.php', $params));
        $this->assertSame([get_string('no_json_file', 'local_notificationsagent')], $messages());
        $_FILES = [];
    }

    /**
     * The list page announces one message from its query string: the import's success.
     */
    public function test_index_shows_only_the_import_status_message(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $messages = static fn(): array => array_map(
            static fn($notification): string => $notification->get_message(),
            \core\notification::fetch()
        );

        $this->run_script('index.php', ['courseid' => $course->id, 'statusmsg' => 'heading']);
        $this->assertSame([], $messages());

        // Control: the import's own key shows its message.
        $this->run_script('index.php', ['courseid' => $course->id, 'statusmsg' => 'import_success']);
        $this->assertSame([get_string('import_success', 'local_notificationsagent')], $messages());
    }

    /**
     * The category tree and the assign modal belong to the site view of a user who may assign rules: a
     * course teacher's page has neither, the administrator's site page has both.
     */
    public function test_index_builds_the_assign_modal_for_the_site_view_only(): void {
        $this->resetAfterTest();
        $category = $this->getDataGenerator()->create_category(['name' => 'Hidden tree category']);
        $course = $this->getDataGenerator()->create_course(['category' => $category->id]);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $this->setUser($teacher);
        $page = $this->run_script('index.php', ['courseid' => $course->id]);
        $this->assertStringNotContainsString('assignTemplateModal', $page);
        $this->assertStringNotContainsString('Hidden tree category', $page);

        // Control: the administrator's site view renders the modal and the tree.
        $this->setAdminUser();
        $page = $this->run_script('index.php', ['courseid' => SITEID]);
        $this->assertStringContainsString('id="assignTemplateModal"', $page);
        $this->assertStringContainsString('Hidden tree category', $page);
        // The links reach the template as plain strings: escaped once, not twice.
        $this->assertStringNotContainsString('&amp;amp;', $page);
        $this->assertMatchesRegularExpression('~href="[^"]*editrule\.php\?[^"]*&amp;type=~', $page);
    }

    /**
     * The report entry of the course navigation shows for a holder of the report capability only.
     */
    public function test_course_navigation_adds_the_report_node_only_with_the_capability(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $context = \context_course::instance($course->id);
        $this->setUser($student);

        $count = function () use ($course, $context): int {
            $parent = new \navigation_node(['text' => 'Course', 'type' => \navigation_node::TYPE_COURSE]);
            $reports = $parent->add('Reports', null, \navigation_node::TYPE_CONTAINER, null, 'coursereports');
            local_notificationsagent_extend_navigation_course($parent, $course, $context);

            return $reports->children->count();
        };

        $this->assertTrue(has_capability('local/notificationsagent:viewassistantreport', $context));
        $this->assertSame(1, $count());

        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('local/notificationsagent:viewassistantreport', CAP_PROHIBIT, $studentrole, $context->id, true);
        $this->assertFalse(has_capability('local/notificationsagent:viewassistantreport', $context));
        $this->assertSame(0, $count());
    }
}
