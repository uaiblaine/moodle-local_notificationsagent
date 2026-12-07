# set_rule_assigned_contexts() moves the rule's own default row to the site course.
s~\$instance->set_default_context\(\$default\);~\$instance->set_default_context(SITEID);~;
