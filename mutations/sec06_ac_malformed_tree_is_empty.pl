# is_empty() answers "empty" for a tree core cannot build, so callers skip it.
s~(\}\s*\} catch \(moodle_exception \$e\) \{\s*)return false;(\s*\}\s*\}\s*return \$result;)~${1}return true;${2}~;
