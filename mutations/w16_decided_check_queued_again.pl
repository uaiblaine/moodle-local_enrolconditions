# W16: a check another condition decided is queued again because a restore was seen.
s#\(base::take_restore_found\(\) && \$outcome === self::OUTCOME_UNKNOWN\)#base::take_restore_found()# or die "W16";
