-- Copyright (C) 2026 E-dem SRL <support@e-dem.com> - GPL v3 or later
-- One periodic VAT return per entity and period.
CREATE TABLE llx_emtvabe_declaration (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity integer DEFAULT 1 NOT NULL,
	ref varchar(30) NOT NULL,
	period_type char(1) NOT NULL,
	period_year integer NOT NULL,
	period_num integer NOT NULL,
	date_start date NOT NULL,
	date_end date NOT NULL,
	date_due date NULL,
	status smallint DEFAULT 0 NOT NULL,
	ask_restitution smallint DEFAULT 0 NOT NULL,
	client_listing_nihil smallint DEFAULT 0 NOT NULL,
	intervat_ref varchar(30) NULL,
	xml_filename varchar(128) NULL,
	xml_sha256 varchar(64) NULL,
	engine_version varchar(10) NULL,
	date_closed datetime NULL,
	fk_user_closed integer NULL,
	note text NULL,
	datec datetime NULL,
	fk_user_author integer NULL,
	tms timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
