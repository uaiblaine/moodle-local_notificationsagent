# A hidden course is entered like a visible one.
s~if \(!\$visible && !has_capability\(.moodle/course:viewhiddencourses., \$context, \$userid\)\)~if (false)~;
