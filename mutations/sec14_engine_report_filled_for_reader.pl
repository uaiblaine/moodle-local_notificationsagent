# The report row is filled for the action's reader, so it keeps what only that reader may see.
s~\$rule->replace_placeholders\(\$context, \$stored, rule::PUBLIC_READER\),~\$rule->replace_placeholders(\$context, \$stored, \$action->get_placeholder_reader((string) \$action->get_parameters())),~;
