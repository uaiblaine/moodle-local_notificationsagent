# A catch-up asks the age of the one element it schedules, not of the rule.
s~foreach \(\$rule->get_conditions\(\) as \$condition\)~foreach ([\$subplugin] as \$condition)~;
