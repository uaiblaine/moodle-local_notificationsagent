# get_users_in_context() finds nobody in the system context.
s~\$userlist->add_from_sql\(.createdby., \$sql, \[\]\);\s*self::add_recipients\(\$userlist\);\s*return;~return;~;
