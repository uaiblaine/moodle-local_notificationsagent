# require_resume_allowed() no longer asks restore_verdict().
s~ \|\| \$this->restore_verdict\(\$courseid\) !== self::RESTORE_ACCEPTED~~;
