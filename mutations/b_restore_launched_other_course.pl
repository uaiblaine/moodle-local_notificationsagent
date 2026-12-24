# Firing counts are restored into another course.
s~if \(\$this->task->get_old_courseid\(\) == \$this->task->get_courseid\(\)\) \{(\s*\$ruleid = \$this->get_restored_ruleid\(\$data\[.ruleid.\]\);\s*// The count of a rule that fires)~if (true) {${1}~;
