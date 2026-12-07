# rules_applying_to_course() answers the rules of every course.
s~AND ctx\.objectid = :courseid\)'~AND (ctx.objectid = :courseid OR ctx.objectid <> :courseid))'~;
