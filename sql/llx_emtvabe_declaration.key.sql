ALTER TABLE llx_emtvabe_declaration ADD UNIQUE INDEX uk_emtvabe_declaration_period (entity, period_type, period_year, period_num);
ALTER TABLE llx_emtvabe_declaration ADD INDEX idx_emtvabe_declaration_dates (entity, status, date_start, date_end);
