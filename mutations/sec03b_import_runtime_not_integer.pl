# sanitise_import_data() keeps the runtime parts as text instead of integers.
s~\(string\) clean_param\(\$value, PARAM_INT\)~(string) \$value~;
