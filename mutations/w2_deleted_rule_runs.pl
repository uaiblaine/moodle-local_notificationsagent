# A rule marked as deleted is for its course.
s~ !== self::RULE_TYPE \|\| \$this->get_deleted\(\)~ !== self::RULE_TYPE~;
