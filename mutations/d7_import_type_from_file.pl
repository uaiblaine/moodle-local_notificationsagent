# import_rule() lets the file decide a template in any course.
s~\$courseid === \(int\) SITEID && \(int\) \(\$data\['type'\] \?\? rule::RULE_TYPE\) === rule::TEMPLATE_TYPE~(int) (\$data['type'] ?? rule::RULE_TYPE) === rule::TEMPLATE_TYPE~;
