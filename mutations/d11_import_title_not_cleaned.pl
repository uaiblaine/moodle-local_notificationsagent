# sanitise_import_data() keeps an imported plain string (the title among them) as given.
s~: clean_param\(\$value, PARAM_TEXT\);~: \$value;~;
