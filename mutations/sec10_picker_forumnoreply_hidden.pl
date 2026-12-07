# The picker lists a forum the editor cannot see.
s~if \(!isset\(\$modinfo->cms\[\$forum->id\]\) \|\| !\$modinfo->cms\[\$forum->id\]->uservisible\) \{~if (false) {~;
