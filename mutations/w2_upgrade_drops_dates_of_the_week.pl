# The upgrade takes a date of this week for an old one.
s~max\(\$moments\) < notificationsagent::now\(\) - WEEKSECS~max(\$moments) < notificationsagent::now()~;
