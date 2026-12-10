# The late scheduler accepts a suspended account.
s~\$DB->record_exists\('user', \['id' => \$userid, 'deleted' => 0, 'suspended' => 0\]\)~\$DB->record_exists('user', ['id' => \$userid, 'deleted' => 0])~;
