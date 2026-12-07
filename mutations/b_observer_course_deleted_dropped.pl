# The course_deleted observer does nothing.
s~(function course_deleted\(course_deleted \$event\) \{)\s*notificationsagent::delete_all_by_course\(\$event->courseid\);~${1}~;
