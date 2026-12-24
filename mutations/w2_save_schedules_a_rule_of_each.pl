# A save writes a trigger for each student in a rule that is not the whole course's.
s~!\$rule->is_broadcast\(\)(\n\s*\|\| !has_capability)~false$1~;
