# can_view() does not ask whether the viewer still has a way into the course.
s~ && !\\local_notificationsagent\\rule::viewer_may_enter\(\$context\)~ \&\& false~;
