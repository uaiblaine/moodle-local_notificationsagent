# execute_action() starts a discussion for all participants of a forum with groups for an owner without accessallgroups.
s~if \(\s*groups_get_activity_groupmode\(\$cm\) != NOGROUPS\s*&& !has_capability\('moodle/site:accessallgroups', \$cm->context, \(int\) \$context->get_rule\(\)->get_createdby\(\)\)\s*\) \{\s*return false;\s*\}~~;
