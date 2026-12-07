# sanitise_import_data() decodes the entities of a plain string again (the old html_entity_decode(format_text())).
s~: clean_param\(\$value, PARAM_TEXT\);~: html_entity_decode(format_text(\$value, FORMAT_HTML), ENT_QUOTES);~;
