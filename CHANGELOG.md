# Changelog

## 1.2.0 — 2026-12-07

Security hardening. No change to the computation of the returns.

### Security
- **The module checks the anti-CSRF token itself** on every action that writes
  (adjustments, application of changes, options, closing and reopening a
  period, XML downloads, which archive the file, classification of an
  invoice, supplier profiles, every setup form, repair). Protection no longer
  depends on the level of `MAIN_SECURITY_CSRF_WITH_TOKEN` chosen on the
  instance. "Apply the changes" and "Repair" are now POST forms instead of
  links.
- **Messages are escaped before being displayed**: errors of the XSD
  validation, VAT codes typed in the VATEX tab, errors of the repair tool and
  raw error messages of the service.
- **Archived XML files leave the documents directory of the module.** They
  were written under `documents/emtvabe/`, which Dolibarr serves to any holder
  of the "read" right, while producing them needs "prepare". They are now in
  `documents/emtvabe_private/`, which nothing serves over HTTP.
- **Third parties**: external users (portal accounts) are refused on every
  page of the module. A user who may not see all third parties (sales
  representative limited to his own) still sees the grids and amounts of the
  return, but names and VAT numbers of third parties are hidden in the detail,
  the alerts and the CSV/PDF exports, and the customer listing, the
  intra-community statement and the supplier page are closed to him.
  Changing the VAT profile of suppliers now also needs the right to
  create/modify third parties.
- CSV export: a cell starting with a tab, a carriage return or a line feed is
  neutralised like the ones starting with `=`, `+`, `-`, `@`.
- Class and library files stop with a 403 when requested directly; `tests/`
  (present only in a Git clone, not in the zip) carries a `.htaccess` that
  closes it on Apache.

### Behaviour changes to know before upgrading
- A user holding only "prepare" can no longer save supplier profiles without
  the right to create/modify third parties.
- A user without "see all third parties" loses the customer listing, the
  intra-community statement, the supplier page and the names in the detail.

### Upgrade notes
Replace the files: the 1.2.0 migration runs by itself on the next page load and
moves the archived XML files of every company to `documents/emtvabe_private/`
(same sub-folders; a file is never overwritten).

## 1.1.1 — 2026-11-30

The update check now sends anonymous statistics (version of the module, of
Dolibarr and of PHP, installation identifier hashed one way, not reversible).
The version file moves from GitHub to e-dem.com. No other change.

## 1.1.0 — 2026-11-28

VATEX codes, document / line classification, Dolibarr 18 to 25.

- **VATEX codes** (exemption codes of e-invoicing): read from the VAT rate
  dictionary of the core (`einvoice_vatex`, Dolibarr 24 and later, detected
  from the schema), then the exemption code of the company (franchise), the
  emPeppol table when present, and a correspondence of emtvabe (VAT code →
  VATEX) editable in the new **VATEX codes** setup tab. On Dolibarr 24+, a
  button fills `einvoice_vatex` for the Belgian rates, after a preview; it
  never overwrites a value. No new table: an upgrade 23 → 24 keeps every
  setting.
- Each sale line now gets the **VAT category and VATEX code** the e-invoice
  should carry, derived from its final operation (an intra-community service
  is AE, not K), shown on the Belgian VAT tab of the invoice, and a public
  read-only API `EmtvabeInvoiceTax` (experimental) for other modules.
- **Default classification of the document + override per line** (customer
  invoices): the default set on an invoice now applies only to its lines at
  0 % whose VAT code does not say otherwise (shipping of an intra-community
  supply follows the goods); taxed lines keep their rate (except "Not
  declared"). A credit note takes the default of the invoice it corrects.
  Supplier invoices keep the 1.0 behaviour (the default applies to every
  line). **Behaviour change**: the setup lists the customer invoices of
  periods not closed whose classification changes; periods closed with 1.0
  stay as filed (only a change made by the user is reported).
- **Mentions grouped by reason**: with two reasons or more on one invoice,
  each mention is numbered and shows its taxable amount (art. 5, § 1, 8° of
  RD no. 1); a single mention prints as before.
- New warnings: VAT code contradicting the default of the invoice, forced
  classification inconsistent with the country of the customer or with the
  VATEX code of the rate, several exemption reasons on one invoice.
- **Compatibility**: Dolibarr 18 to 25 (beta), tested on 18.0.8, 19.0.4,
  20.0.4, 21.0.1, 22.0.4, 23.0.2, 24.0.0-beta and 25.0.0-beta. Translations
  safe with the `sprintf()` of Dolibarr 18-19 (no lone `%`).
- Franchise scheme: the exemption code of the company is only a detail of the
  franchise; intra-community services and exports of a franchisee keep their
  classification.
- Setup: the VATEX tab warns on a code missing from the VATEX list published
  by Peppol and on a VATEX code put on a taxed rate; filling the core
  dictionary is reserved to administrators and to the rates of the current
  entity. Numbered mentions show their base in the currency of the invoice.
- Fixes: automatic database migration after an update of the module files
  (the check was tied to 1.0.0); fatal error on the Belgian VAT tab of an
  invoice whose third party was deleted; free text of the PDF left modified
  when a PDF generation failed.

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
