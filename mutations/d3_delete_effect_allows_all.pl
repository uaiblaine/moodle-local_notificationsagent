# allows(EFFECT_DELETE) answers true for everybody.
s~(case self::EFFECT_DELETE:(?:\s*//[^\n]*)*\s*)return \$isowner~${1}return true || \$isowner~;
