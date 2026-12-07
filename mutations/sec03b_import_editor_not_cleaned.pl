# sanitise_import_data() keeps the HTML of an editor value as imported.
s~clean_text\(\$data\['text'\], \(int\) \$data\['format'\]\)~\$data['text']~;
