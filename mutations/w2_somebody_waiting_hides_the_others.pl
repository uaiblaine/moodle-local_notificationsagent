# A rule that waits for one student in a shown course is not scheduled for the others.
s~(\n\s*)(\$rule->rebuild_triggers_for_course\()~$1if (\$waiting) {$1    continue;$1}$1$2~;
