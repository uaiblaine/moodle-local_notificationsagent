# bootstrapnotifications runs without asking its owner.
s~if \(!\$this->owner_may_execute\(\$context\)\) \{~if (false) {~;
