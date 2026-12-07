# identity_value() shows a course-members-only e-mail address to a reader who is not a participant.
s~\(\$maildisplay === \\core_user::MAILDISPLAY_COURSE_MEMBERS_ONLY && is_enrolled\(\$context, \$readerid, '', true\)\)~\$maildisplay === \\core_user::MAILDISPLAY_COURSE_MEMBERS_ONLY~;
