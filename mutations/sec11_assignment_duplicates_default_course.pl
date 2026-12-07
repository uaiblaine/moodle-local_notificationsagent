# set_rule_assigned_contexts() writes the default course again as an assigned target.
s~array_diff\(array_unique\(array_map\('intval', \$courses\)\), \[\$default\]\)~array_unique(array_map('intval', \$courses))~;
