# get_any_new_content() binds a time that is not a plain integer.
s~if \(!\(is_int\(\$eventtimecreated\) \|\| \(is_string\(\$eventtimecreated\) && ctype_digit\(\$eventtimecreated\)\)\)\) \{~if (false) {~;
