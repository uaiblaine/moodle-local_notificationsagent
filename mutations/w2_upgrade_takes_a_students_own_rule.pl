# The upgrade gives the course the count of a student's own rule.
s~if \(!\$context \|\| !has_capability\([^;{]*\(int\) \$ownerid\)\) \{~if (!\$context) {~;
