# G06: to_json() gives an empty string for a tree it cannot write.
s#self::JSON_FLAGS \| JSON_THROW_ON_ERROR#self::JSON_FLAGS# or die "G06";
