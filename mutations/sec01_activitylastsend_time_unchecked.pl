# get_cmidfiles() binds a time that is not a plain integer.
s~if \(!\(is_int\(\$time\) \|\| \(is_string\(\$time\) && ctype_digit\(\$time\)\)\)\) \{~if (false) {~;
