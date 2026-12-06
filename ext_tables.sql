#
# Aggregated outbound policy decisions of EXT:nr_http_guard, one row per hour bucket and
# combination of caller, destination identifier, scheme, port, mode, decision, reason code,
# endpoint profile and address class. No URLs, paths, headers or payloads are stored.
#
CREATE TABLE tx_nrhttpguard_decision_stat (
	bucket int(11) unsigned DEFAULT '0' NOT NULL,
	key_hash varchar(64) DEFAULT '' NOT NULL,
	caller varchar(128) DEFAULT '' NOT NULL,
	host varchar(255) DEFAULT '' NOT NULL,
	host_mode varchar(8) DEFAULT '' NOT NULL,
	scheme varchar(8) DEFAULT '' NOT NULL,
	port int(11) unsigned DEFAULT '0' NOT NULL,
	guard_mode varchar(16) DEFAULT '' NOT NULL,
	decision varchar(16) DEFAULT '' NOT NULL,
	reason_code varchar(32) DEFAULT '' NOT NULL,
	profile_id varchar(64) DEFAULT '' NOT NULL,
	address_class varchar(64) DEFAULT '' NOT NULL,
	hits bigint(20) unsigned DEFAULT '0' NOT NULL,
	first_seen int(11) unsigned DEFAULT '0' NOT NULL,
	last_seen int(11) unsigned DEFAULT '0' NOT NULL,

	PRIMARY KEY (bucket, key_hash)
);
