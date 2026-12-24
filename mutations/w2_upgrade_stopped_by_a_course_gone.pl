# A rule of a course that is gone stops the upgrade.
s~catch \(\\Throwable \$e\)~catch (\\UnexpectedValueException \$e)~g;
