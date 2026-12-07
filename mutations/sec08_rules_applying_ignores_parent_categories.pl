# rules_applying_to_course() leaves out the rules assigned to a parent category.
s~array_merge\(\$category->get_parents\(\), \[\(int\) \$category->id\]\)~[(int) \$category->id]~;
