# owner_may_use_availability() lets a deleted or suspended owner's tree run.
s~if \(!\$owner \|\| \$owner->deleted \|\| \$owner->suspended\) \{~if (!\$owner) {~;
