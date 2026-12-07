# import_rule() stores the decoded title as given.
s~clean_param\(\s*(\(string\) \(\$data\[.title.\] \?\? ..\)),\s*empty\(\$CFG->formatstringstriptags\) \? PARAM_CLEANHTML : PARAM_TEXT\s*\)~${1}~;
