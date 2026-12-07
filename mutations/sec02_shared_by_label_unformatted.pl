# The "shared by" label carries the course short name as stored, not filtered by format_string().
s~'coursename' => format_string\(\s*\$coursename->shortname,\s*true,\s*\[[^\]]*\]\s*\)~'coursename' => \$coursename->shortname~;
