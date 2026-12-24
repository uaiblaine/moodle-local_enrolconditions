# Q03: an enrolment in a disabled instance counts.
s# AND e\.status = :enforcestatus AND \(\$where\)"# AND e.status >= :enforcestatus AND (\$where)"# or die "Q03";
