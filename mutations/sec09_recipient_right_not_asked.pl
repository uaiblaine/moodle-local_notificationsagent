# owner_may_execute() lets an owner without managecourserule act on somebody else.
s~\$targetid !== \$ownerid\s*&& !has_capability\('local/notificationsagent:managecourserule', \$coursecontext, \$ownerid\)~false~;
