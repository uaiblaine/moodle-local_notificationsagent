# The assign modal is rendered on every view, not only the site's.
s~\{\{\#iscontextsite\}\}(\n<div class="modal fade" id="assignTemplateModal")~${1}~;
s~\{\{/iscontextsite\}\}(\s*)\z~${1}~;
