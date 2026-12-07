# rule::before_delete() no longer erases the rule and its rows.
s~rule_eraser::erase_rules\(\[\(int\) \$this->get_id\(\)\]\);~~;
