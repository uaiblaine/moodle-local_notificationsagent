# A rule with no date of its own is brought to every course of its category.
s~return \$dates->startdate < \$upgraded \|\| self::is_course_over\(\$courseid\);~return false;~;
