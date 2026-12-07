# identity_value() shows a course-members-only e-mail address to a reader who shares no course with the person.
s~\(\$maildisplay === \\core_user::MAILDISPLAY_COURSE_MEMBERS_ONLY && enrol_sharing_course\(\$person, \$readerid\)\)~\$maildisplay === \\core_user::MAILDISPLAY_COURSE_MEMBERS_ONLY~;
