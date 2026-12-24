# A save in a hidden course drops the triggers nothing replaces.
s~if \(notificationsagent::is_course_visible_for_rules\(\$courseid\)\) \{(\s*\$this->delete_triggers)~if (true) {$1~;
