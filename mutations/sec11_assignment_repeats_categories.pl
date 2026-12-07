# set_rule_assigned_contexts() writes a repeated category id once per repetition.
s~array_values\(array_unique\(array_map\('intval', \$categories\)\)\)~array_values(array_map('intval', \$categories))~;
