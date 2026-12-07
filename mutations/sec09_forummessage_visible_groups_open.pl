# The group-mode guard of forummessage applies to separate groups only, not to visible groups.
s~groups_get_activity_groupmode\(\$cm\) != NOGROUPS~groups_get_activity_groupmode(\$cm) == SEPARATEGROUPS~;
