# The first of the days still to come is no date of the rule.
s~return \$startdate > notificationsagent::now\(\) \? \$startdate : null;~return null;~;
