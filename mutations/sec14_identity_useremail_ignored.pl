# identity_value() shows an e-mail address to a reader holding moodle/course:useremail regardless of "maildisplay" (control: the capability is dropped).
s~\n\s*\|\| has_capability\('moodle/course:useremail', \$context, \$readerid\)~~;
