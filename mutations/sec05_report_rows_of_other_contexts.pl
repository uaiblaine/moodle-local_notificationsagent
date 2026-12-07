# initialise() lets a context of another level read every row (the base condition that empties them is gone).
s~\n\s*\$this->add_base_condition_sql\('1 = 0'\);~~;
