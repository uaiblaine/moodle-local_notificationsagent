# A role assignment without an active enrolment is a way in.
s~return is_viewing\(\$context, \$userid\) \|\| is_enrolled\(\$context, \$userid, .., true\);~return true;~;
