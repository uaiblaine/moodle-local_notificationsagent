# A share review no longer needs a rule its owner offered.
s~return \(int\) \$this->get_shared\(\) === self::SHARED_RULE;~return true;~;
