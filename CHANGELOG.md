# Changelog

## 1.0.0 — 2026-11-27

First public release.

- Periodic Belgian VAT return (form 625 grids 00 to 88, 54 to 64, 71 / 72)
  computed from validated customer and supplier invoices, by month or quarter.
- Classification of every invoice line (Belgian rates, intra-community
  supplies and services, triangular sales, exports, co-contractor reverse
  charge, purchases with reverse charge from the EU and outside the EU,
  imports with or without ET 14000, foreign VAT), with the rule applied shown
  on screen; overrides per invoice and per line.
- Purchase profiles (grid 81 / 82 / 83 and deductible share) per line, product
  or supplier, with a bulk screen for suppliers.
- Credit notes as the FPS Finance requires: never netted in output grids
  (48 / 49 / 64), deducted from input grids with carry-over of a negative
  result to the next period (84 / 85 / 63).
- Alerts (blocking ones stop the file), Intervat consistency checks, traced
  manual adjustments, drill-down to the invoices.
- Closing (freezing) of a filed period with a snapshot; documents dated in a
  closed period go to the first open period; changes to a filed document are
  reported and turned into adjustments; reopening with a reason; journal.
- Intervat XML of the return, of the intra-community listing and of the annual
  client listing, validated against the official XSD shipped with the module.
- PDF summary and CSV detail for the accountant.
- Belgian VAT mentions on invoices (any PDF model): reverse charge, long
  co-contractor mention (art. 20 RD no. 1), intra-community supply, export,
  service outside the EU, exemption, 6 % renovation (legal text), franchise
  scheme; texts in French and Dutch from the legal texts, editable.
- French, Dutch and English; permissions; multi-company.
