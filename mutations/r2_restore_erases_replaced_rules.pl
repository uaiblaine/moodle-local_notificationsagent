# Deleting a course's contents on restore erases the rules, not just their assignment.
s~rule_eraser::detach_context\(CONTEXT_COURSE, \$courseid, null, array_values\(\$replaced\)\);~rule_eraser::erase_rules(array_values(\$replaced));~;
