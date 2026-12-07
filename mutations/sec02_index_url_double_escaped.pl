# index.php hands the template a moodle_url object, which the template then escapes a second time.
s~'newrule' => \$newruleurl->out\(false\),~'newrule' => \$newruleurl,~;
