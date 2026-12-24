# A catch-up starts a stopped rule again.
s~\$happened <= \$mark->ruleoff \|\| \$happened < \$upgraded~\$mark->startdate !== null~;
