-- Copyright (C) 2026 E-dem SRL <support@e-dem.com> - GPL v3 or later
-- Grids of a closed return (written when the period is closed).
CREATE TABLE llx_emtvabe_declaration_grid (
	rowid integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_declaration integer NOT NULL,
	grid varchar(2) NOT NULL,
	amount_computed double(24,8) DEFAULT 0 NOT NULL,
	amount_adjust double(24,8) DEFAULT 0 NOT NULL,
	carry_in double(24,8) DEFAULT 0 NOT NULL,
	carry_out double(24,8) DEFAULT 0 NOT NULL,
	amount_final double(24,8) DEFAULT 0 NOT NULL
) ENGINE=innodb;
