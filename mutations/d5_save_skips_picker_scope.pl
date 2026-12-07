# require_elements_allowed() no longer asks the element's validation (picker scope).
s~if \(!self::element_valid\(\$plugin, \(int\) \$data->courseid\)\) \{~if (false) {~;
