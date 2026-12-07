# The import modal no longer asks importrule.
s~if \(!has_capability\(.local/notificationsagent:importrule., \$context\)\) \{\s*throw new moodle_exception\(.importrulemissingcapability., .local_notificationsagent.\);\s*\}~~;
