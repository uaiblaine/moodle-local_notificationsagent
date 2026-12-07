# get_users_in_context() no longer lists the users of the course's own rows.
s~\$userlist->add_from_sql\('userid', \$sql, \['courseid' => \$context->instanceid\]\);~~;
