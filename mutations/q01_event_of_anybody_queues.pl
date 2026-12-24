# Q01: an observed event queues a task for a user with nothing to check.
s#if \(!\(new enforcer\(\)\)->has_enrolment_in_mode\(\$userid, enforceable::CHECK_EVENTS\)\) \{#if (false) {# or die "Q01";
