# The text sent is filled for the evaluated user whatever the action's reader.
s~\$rule->replace_placeholders\(\$context, \$stored, \$action->get_placeholder_reader\(\(string\) \$action->get_parameters\(\)\)\),~\$rule->replace_placeholders(\$context, \$stored),~;
