ALTER TABLE llx_emtvabe_declaration_line ADD INDEX idx_emtvabe_declaration_line_decl (fk_declaration);
ALTER TABLE llx_emtvabe_declaration_line ADD INDEX idx_emtvabe_declaration_line_src (source_type, fk_source_line);
