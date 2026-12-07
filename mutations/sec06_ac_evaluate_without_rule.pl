# owner_may_use_availability() answers "yes" when the context has no rule.
s~if \(!\$rule\) \{\s*return false;\s*\}~if (!\$rule) {\n            return true;\n        }~;
