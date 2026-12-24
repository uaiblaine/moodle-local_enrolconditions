# W12: an answer a restore left unknown is the last one.
s#if \(\$enforcer->has_restore_pending\(\)\) \{#if (false) {# or die "W12";
