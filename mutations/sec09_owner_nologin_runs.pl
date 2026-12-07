# owner_may_execute() lets an owner whose auth is "nologin" run.
s~ \|\| \$owner->auth === 'nologin'~~;
