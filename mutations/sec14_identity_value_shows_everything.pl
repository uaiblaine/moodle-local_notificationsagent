# identity_value() answers the field to every reader.
s~(\$value = \(string\) \(\$person->\{\$field\} \?\? ''\);)~${1}\n        return \$value;~;
