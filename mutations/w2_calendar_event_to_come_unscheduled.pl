# A calendar event still to come schedules nothing.
s~\$timereturn = max\(notificationsagent::now\(\), \$this->get_moment\(\$context\)\);~\$timereturn = \$timeaccess >= \$timeevent ? max(notificationsagent::now(), \$this->get_moment(\$context)) : null;~;
