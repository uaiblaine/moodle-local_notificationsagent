# identity_value() shows a "hiddenuserfields" field to a reader without moodle/course:viewhiddenuserfields.
s~\n\s*&& \(!\$hidden \|\| has_capability\('moodle/course:viewhiddenuserfields', \$context, \$readerid\)\);~;~;
