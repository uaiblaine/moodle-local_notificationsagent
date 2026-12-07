# validation() accepts a module type name that is not one the site offers.
s~\$known = is_string\(\$modname\) && array_key_exists\(\$modname, get_module_types_names\(\)\)\s*&& !in_array\(\$modname, self::UNUSED_TYPES, true\);~\$known = true;~;
