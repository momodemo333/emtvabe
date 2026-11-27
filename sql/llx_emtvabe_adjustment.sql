-- Copyright (C) 2026 E-dem SRL <support@e-dem.com> - GPL v3 or later
-- Manual adjustments of a return, with reason and author.
CREATE TABLE llx_emtvabe_adjustment (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_declaration integer NOT NULL,
	grid varchar(2) NOT NULL,
	amount double(24,8) DEFAULT 0 NOT NULL,
	label varchar(255) NOT NULL,
	fk_declaration_source integer NULL,
	fk_user_author integer NULL,
	datec datetime NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
