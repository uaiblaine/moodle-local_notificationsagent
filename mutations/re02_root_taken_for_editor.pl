# The root of the file is taken for an editor value again (both halves of the editor test go: depth and key set).
s~            \$depth > 0\n~            true\n~;
s~            && !array_diff_key\(\$data, \[.text. => 1, .format. => 1, .itemid. => 1\]\)~            \&\& true~;
