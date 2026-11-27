-- Copyright (C) 2026 E-dem SRL <support@e-dem.com> - GPL v3 or later
-- Snapshot of a closed return: one row per amount posted to a grid by a
-- document line (a line without amount gets one row with an empty grid).
CREATE TABLE llx_emtvabe_declaration_line (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_declaration integer NOT NULL,
	source_type varchar(20) NOT NULL,
	fk_source integer NOT NULL,
	fk_source_line integer NOT NULL,
	doc_ref varchar(128) NULL,
	doc_date date NULL,
	fk_soc integer NULL,
	operation_code varchar(20) NULL,
	grid varchar(2) NULL,
	amount double(24,8) DEFAULT 0 NOT NULL,
	late smallint DEFAULT 0 NOT NULL,
	rule_trace varchar(64) NULL,
	line_hash varchar(32) NULL,
	regularized smallint DEFAULT 0 NOT NULL
) ENGINE=innodb;
