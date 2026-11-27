-- Copyright (C) 2026 E-dem SRL <support@e-dem.com> - GPL v3 or later
-- Journal: closing, reopening, files generated, adjustments.
CREATE TABLE llx_emtvabe_event (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	fk_declaration integer NULL,
	code varchar(30) NOT NULL,
	label varchar(255) NULL,
	fk_user integer NULL,
	datec datetime NULL,
	data text NULL
) ENGINE=innodb;
