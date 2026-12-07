# itemgraded get_ui() lists a grade item whose module is missing (it takes a placeholder id for the absent module).
s~if \(!\$cm \|\| !isset\(\$modinfo->cms\[\$cm->id\]\) \|\| !\$modinfo->cms\[\$cm->id\]->uservisible\) \{\s*continue;\s*\}~\$cm = \$cm ?: (object) ['id' => -1];~;
