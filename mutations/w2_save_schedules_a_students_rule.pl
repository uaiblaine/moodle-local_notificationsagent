# A save of a rule a student wrote for themselves writes a trigger for each of the others.
s~(!\$rule->is_broadcast\(\))\n\s*\|\| !has_capability\([^\n]*~$1~;
