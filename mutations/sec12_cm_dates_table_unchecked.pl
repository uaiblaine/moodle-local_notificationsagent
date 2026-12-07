# get_cm_dates() uses the table name of the administrator's setting line without checking it against the schema.
s~preg_match\(\$identifier, \$table\) && \$manager->table_exists\(\$table\)~true~;
