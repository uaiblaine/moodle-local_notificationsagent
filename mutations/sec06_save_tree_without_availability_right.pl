# require_elements_allowed() takes an availability tree from a user who may not write one.
s~\(!self::availability_allowed\(\$context\) \|\| !self::element_valid\(\$plugin, \(int\) \$data->courseid\)\)~(!self::element_valid(\$plugin, (int) \$data->courseid))~;
