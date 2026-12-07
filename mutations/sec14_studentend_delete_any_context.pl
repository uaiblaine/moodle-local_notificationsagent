# delete_data_for_user() deletes the rows of a context that is not a course with the same instance id.
s~if \(!\$context instanceof \\context_course\) \{\s*continue;\s*\}~~;
