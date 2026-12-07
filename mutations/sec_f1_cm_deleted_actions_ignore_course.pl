# The module-deleted observer reads the actions naming the module in every rule, of any course.
s~"ruleid \{\$insql\} AND " \. \$DB->sql_like~"ruleid > 0 AND " . \$DB->sql_like~;
