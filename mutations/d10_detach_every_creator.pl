# Erasure for one user detaches the rules of every creator.
s~rule_eraser::detach_context\(\$context->contextlevel, \$context->instanceid, \$userids\);~rule_eraser::detach_context(\$context->contextlevel, \$context->instanceid, null);~;
