# A restore takes the rule name raw.
s~clean_param\(\$data\['name'\] \?\? '', \$nametype\)~\$data['name'] ?? ''~;
