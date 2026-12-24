# A period that has begun is announced as a date of this week.
s~return \$startdate > notificationsagent::now\(\) \? \$startdate : null;~return \$startdate;~;
