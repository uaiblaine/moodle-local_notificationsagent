# get_cm_dates() uses the column names of the setting line without checking them against the schema.
s~preg_match\(\$identifier, \$column\) && \$manager->field_exists\(\$table, \$column\)~true~;
