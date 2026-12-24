# W13: every unknown is taken for one that a restore explains.
s#\(base::take_restore_found\(\) && \$outcome === self::OUTCOME_UNKNOWN\)#(\$outcome === self::OUTCOME_UNKNOWN)# or die "W13";
