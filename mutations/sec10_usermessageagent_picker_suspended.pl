# The recipient picker lists users whose enrolment is suspended or ended.
s~get_enrolled_users\(\$context, '', 0, 'u\.\*', null, 0, 0, true\)~get_enrolled_users(\$context, '', 0, 'u.*', null, 0, 0, false)~;
