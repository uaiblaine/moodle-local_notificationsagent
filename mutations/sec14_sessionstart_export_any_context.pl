# export_user_data() reads the rows of a context that is not a course with the same instance id.
s~(// The rows are keyed by course id: a context of another level with the same instance id is not theirs\.\s*)if \(!\$context instanceof \\context_course\) \{\s*continue;\s*\}~${1}~;
