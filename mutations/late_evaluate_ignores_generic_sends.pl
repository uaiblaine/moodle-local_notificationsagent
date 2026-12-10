# A student's own trigger of a generic rule counts only their launched row, not the generic notifications they got.
s~if \(\$rule->get_isgeneric\(\) && \$this->get_userid\(\) > 0\) \{~if (false) {~;
