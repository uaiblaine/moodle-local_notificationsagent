# require_elements_allowed() takes an entry whose edit action the form never posts.
s~\} else \{\s*throw \$invalid;\s*\}(\s*\$plugin = notificationplugin::create_instance\(\$key, \$type)~}${1}~;
