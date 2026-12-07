# A failing trigger pauses the rule for every course, even a shared one.
s~if \(broken_rule::is_single_course_rule\(\(int\) \$trigger->ruleid, \(int\) \$trigger->courseid\)\) \{~if (true) {~;
