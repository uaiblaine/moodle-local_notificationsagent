# require_elements_allowed() takes an entry whose edit action the form never posts.
s~\} else if \(\$action !== editrule_form::FORM_JSON_ACTION_INSERT\) \{\s*throw \$invalid;\s*\}~}~;
