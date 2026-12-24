# A category reaches no course below it.
s~(array_map\('intval', \$assigned\['category'\]\),\s*)notificationsagent::get_category_ids_of_course\(\$courseid\)~$1array_slice(notificationsagent::get_category_ids_of_course(\$courseid), -1)~;
