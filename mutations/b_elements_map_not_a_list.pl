# require_elements_allowed() takes a JSON map that does not decode to a list.
s~if \(!is_array\(\$entries\)\) \{\s*throw \$invalid;\s*\}~\$entries = is_array(\$entries) ? \$entries : [];~;
