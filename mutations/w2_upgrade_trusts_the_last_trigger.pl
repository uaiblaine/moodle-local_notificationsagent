# The upgrade takes the last trigger handled for a recent moment.
s~max\(\$lastread, notificationsagent::now\(\) - WEEKSECS\)~\$lastread~;
