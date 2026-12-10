# The late-enrolment observer of activityend schedules a student whose enrolment is not active.
s~if \(empty\(\$conditions\) \|\| !is_enrolled\(\\context_course::instance\(\$courseid\), \$userid, '', true\)\) \{~if (empty(\$conditions)) {~;
