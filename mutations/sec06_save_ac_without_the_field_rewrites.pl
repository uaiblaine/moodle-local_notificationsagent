# save_form_ac() runs when the form left the availability field out (a user who may not write a tree).
s~if \(!property_exists\(\$data, editrule_form::FORM_JSON_AC\)\) \{\s*return false;\s*\}~~;
