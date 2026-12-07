# The picker lists a forum the editor cannot see.
s~if \(\(\$modinfo->cms\[\$forum->id\] \?\? null\)\?->uservisible\) \{~if (true) {~;
