# allows() no longer asks whether the rule belongs to the course.
s~if \(!\$this->in_course_scope\(\$courseid\)\) \{\s*return false;\s*\}~~;
