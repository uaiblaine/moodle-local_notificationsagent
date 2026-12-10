# itemgraded validation passes a stored grade item that does not read as an id to the query.
s~\$isid = is_int\(\$gradeitemid\) \|\| \(is_string\(\$gradeitemid\) && ctype_digit\(\$gradeitemid\)\);~\$isid = true;~;
