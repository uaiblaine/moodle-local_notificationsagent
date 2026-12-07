# allows(EFFECT_MANAGE) answers true for everybody.
s~(case self::EFFECT_MANAGE:(?:\s*//[^\n]*)*\s*)return \$isowner~${1}return true || \$isowner~;
