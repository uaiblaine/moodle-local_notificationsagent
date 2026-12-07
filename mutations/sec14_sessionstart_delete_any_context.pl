# delete_data_for_user() deletes the rows of a context that is not a course with the same instance id.
s~(foreach \(\$contextlist->get_contexts\(\) as \$context\) \{\s*)if \(!\$context instanceof \\context_course\) \{\s*continue;\s*\}(\s*\$DB->delete_records\('notificationsagent_crseview')~${1}${2}~;
