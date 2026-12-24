# G05: a configuration json_encode() cannot write makes a valid tree.
s#return json_encode\(\$config, self::JSON_FLAGS, self::MAX_CONFIG_DEPTH\) !== false;#return true;# or die "G05";
