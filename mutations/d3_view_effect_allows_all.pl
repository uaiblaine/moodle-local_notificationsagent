# allows(EFFECT_VIEW) answers true for everybody in the rule's scope.
s~(case self::EFFECT_VIEW:(?:\s*//[^\n]*)*\s*)return \$manageall~${1}return true || \$manageall~;
