-- Copyright (C) 2026 E-dem SRL <support@e-dem.com> - GPL v3 or later
-- Purchase profiles: grid 81 / 82 / 83 and deductible share of the VAT.
CREATE TABLE llx_emtvabe_profile (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	code varchar(20) NOT NULL,
	grid varchar(2) NULL,
	deductible_pct double(6,2) DEFAULT 100 NOT NULL,
	rc_rate double(6,3) NULL,
	active smallint DEFAULT 1 NOT NULL,
	position integer DEFAULT 0 NOT NULL
) ENGINE=innodb;
