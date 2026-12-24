# Q07: the queued re-check may read a replica that has not the change yet.
s#enforcer::read_from_primary\(\);## or die "Q07";
