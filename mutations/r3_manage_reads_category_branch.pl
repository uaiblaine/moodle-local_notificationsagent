# EFFECT_MANAGE reads the category-assigned list again (not bound to the viewed course).
s~self::get_course_rules\(\$courseid, true, \$this->get_id\(\), false, true\)~self::get_course_rules(\$courseid, true, \$this->get_id())~;
