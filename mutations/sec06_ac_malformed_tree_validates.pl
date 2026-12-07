# validation() answers "valid" for a tree core cannot build.
s~(new customtree\(\$structure\);\s*\} catch \(moodle_exception \$e\) \{\s*)return false;~${1}return true;~;
