# index.php prints the language string named by the query string.
s~if \(\$statusmsg === 'import_success'\) \{(\s*\\core\\notification::success\()get_string\('import_success', 'local_notificationsagent'\)~if (\$statusmsg !== '') {${1}get_string(\$statusmsg, 'local_notificationsagent')~;
