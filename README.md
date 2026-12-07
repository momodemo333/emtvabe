# emtvabe — Belgian VAT for Dolibarr

[![License: GPL v3](https://img.shields.io/badge/license-GPL%20v3-blue.svg)](LICENSE)
[![Dolibarr](https://img.shields.io/badge/Dolibarr-18%E2%80%9325-263c5c.svg)](https://www.dolibarr.org)
[![PHP](https://img.shields.io/badge/PHP-%E2%89%A5%208.1-777bb4.svg)](https://www.php.net)
[![Latest release](https://img.shields.io/github/v/release/momodemo333/emtvabe)](https://github.com/momodemo333/emtvabe/releases/latest)

**emtvabe** prepares the **Belgian periodic VAT return** from the invoices you
already have in Dolibarr ERP/CRM, produces the **Intervat XML file** (validated
against the official schema), the **intra-community listing** and the **annual
client listing**, and prints the **Belgian VAT mentions** on your invoices.

Free and open source (GPL v3). 🇫🇷 [Lire en français](README.fr.md)

> **Disclaimer.** emtvabe helps you prepare your VAT returns; it does not
> replace your own check or your accountant. You remain responsible for the
> classification of your operations, the figures you declare and the filing.
> This project is not affiliated with or endorsed by the Belgian FPS Finance.

**Nederlands.** emtvabe bereidt de periodieke Belgische btw-aangifte voor op
basis van de facturen in Dolibarr, maakt het Intervat-XML-bestand aan
(gevalideerd tegen het officiële schema), de intracommunautaire opgave en de
jaarlijkse klantenlisting, en drukt de Belgische btw-vermeldingen af op uw
facturen (wettelijke teksten in het Nederlands en het Frans). De module is
volledig vertaald in het Nederlands. U en uw boekhouder blijven verantwoordelijk
voor de aangifte; de module is niet verbonden aan de FOD Financiën.

## Who is it for?

Belgian VAT-registered companies under the **normal scheme** that invoice with
Dolibarr and file monthly or quarterly returns — either themselves in Intervat,
or through their accountant, who receives a clean file (XML, PDF summary, CSV
detail) instead of retyping every invoice.

## Features

- **Periodic return** (form 625): grids 00 to 88, 54 to 64 and the balance
  71 / 72, computed from validated customer and supplier invoices, by month or
  quarter, with the due date (25th for quarterly filers, 20th for monthly
  filers, official calendar dates when known).
- **Automatic classification of every line**: Belgian rates 6 / 12 / 21 %,
  intra-community supplies of goods and services, triangular sales, exports,
  services outside the EU, co-contractor reverse charge (art. 20 RD no. 1),
  purchases with reverse charge from the EU and outside the EU, imports (with
  or without ET 14000 authorisation), foreign VAT. The rule applied is shown on
  every line; you can force a classification per invoice or per line.
- **Reverse-charged VAT computed** (grids 55, 56, 57 and the deductible part
  in 59) — Dolibarr does not store it.
- **Purchase profiles**: grid 81 (goods), 82 (services) or 83 (capital goods)
  and deductible share (cars 50 %, restaurant 0 %…), per line, product or
  supplier, with a bulk screen for suppliers sorted by amount.
- **Credit notes as the FPS Finance requires**: never netted in output grids
  (48, 49, 64); deducted from input grids with carry-over of a negative result
  to the next return (84, 85, 63).
- **Alerts and checks**: blocking alerts (0 % sale to a Belgian customer
  without reason, EU customer without VAT number, unknown rate, missing
  country…) stop the file; Intervat consistency warnings are shown before you
  file.
- **Drill-down** from each grid to the invoices; **traced adjustments** (grid,
  signed amount, mandatory reason, author) for what is not an invoice
  (VAT paid at customs, revisions…).
- **Frozen periods**: once filed, a period is closed with a snapshot. A
  document dated in a filed period goes to the first open period; a filed
  document that changes is reported and turned into adjustments, as Belgian
  rules no longer allow correcting a return after its due date. Reopening
  needs a reason; everything is logged.
- **Intervat XML** of the return, the intra-community listing (codes L / T / S,
  corrections of earlier periods) and the annual client listing (Belgian VAT
  numbers, threshold of € 250), each validated against the **official XSD**
  shipped with the module before download.
- **For your accountant**: PDF summary and CSV detail of every return.
- **Belgian VAT mentions on invoices**, with any PDF model and without a model
  of its own: "Autoliquidation / Btw verlegd", the long co-contractor mention
  of art. 20 RD no. 1, exempt intra-community supply, export, service outside
  the EU, exemption art. 44, the 6 % renovation mention (legal text), franchise
  scheme. French and Dutch texts taken from the legal texts, editable.
- **VATEX codes and e-invoicing**: each sale line gets the VAT category and
  the exemption code (VATEX) its e-invoice should carry, derived from the
  operation retained. Codes are read from the rate dictionary of the core
  (`einvoice_vatex`, Dolibarr 24+), the emPeppol table or the emtvabe
  correspondence; on Dolibarr 24+, one button fills the dictionary.
- **Default per invoice, override per line**: a default classification of the
  invoice for its lines at 0 % (shipping of an intra-community supply follows
  the goods), an override on any line; several reasons on one invoice print
  numbered mentions with their taxable amount.
- French, Dutch and English; permissions (read, prepare, close, set up);
  multi-company.

## Screenshots

| | |
|---|---|
| ![Grids of a quarterly return](docs/screenshots/return-grids.png) | ![Detail of a grid, down to the invoices](docs/screenshots/return-detail.png) |
| Grids of a quarterly return | Detail of a grid, down to the invoices |
| ![Belgian VAT tab of an invoice](docs/screenshots/invoice-tab.png) | ![Periods of the year](docs/screenshots/periods.png) |
| Belgian VAT tab of an invoice | Periods of the year |

## Installation

1. Download `module_emtvabe-x.y.z.zip` from the
   [latest release](https://github.com/momodemo333/emtvabe/releases/latest)
   and install it in **Home > Setup > Modules > Deploy/install external
   module**, or unzip it into `htdocs/custom/`.
   With Git: `git clone https://github.com/momodemo333/emtvabe.git htdocs/custom/emtvabe`.
   Prefer the zip in production: a clone also puts `.git/` and `tests/` under
   the web root (`tests/` is closed by a `.htaccess` on Apache; close `.git/`
   in your web server configuration).
2. Enable **Belgian VAT (emtvabe)** in **Home > Setup > Modules** (Financial
   modules).
3. Check **Home > Setup > Company**: country Belgium and a valid VAT number.
4. In the module setup, choose the periodicity (quarterly / monthly) and the
   options (ET 14000, regularisation of credit notes on reverse-charged
   purchases).
5. Set the purchase profile of your main suppliers (**Billing > Belgian VAT >
   Supplier purchase profiles**).

Requirements: Dolibarr 18 to 25 (see [Compatibility](#compatibility)), PHP ≥ 8.1 with the `dom`
extension, MySQL or MariaDB; modules Invoices and Third parties enabled.

## How a return is prepared

1. Open **Billing > Belgian VAT > Periodic returns** and the period.
2. Solve the **blocking alerts** (Alerts tab): each one links to the invoice,
   where the **Belgian VAT** tab shows the classification of every line and
   lets you force it.
3. Check the grids, add adjustments if needed, then **download the Intervat
   XML** (Files tab) and upload it in Intervat (or send the PDF and CSV to your
   accountant).
4. After filing, **close the period**: it is frozen, and the next return
   carries over late documents, changes and negative input grids.

The classification rules and the grid of every operation are described in the
[user guide](docs/USER-GUIDE-EN.md) ([français](docs/USER-GUIDE.md)).

## Compatibility

Each version was tested by installing the release zip on a clean instance,
enabling the module, running the integration tests (in a rolled-back
transaction: return, Intervat XML validated against the XSD, listings, PDF
mentions, closing and reopening, VATEX codes), checking every page of the
module, then uninstalling it.

| Dolibarr | PHP | VATEX source | Result (1.1.0) |
|---|---|---|---|
| 18.0.8 | 8.1 | emtvabe correspondence | ✅ 126 / 126 |
| 19.0.4 | 8.1 | emPeppol table + emtvabe | ✅ 126 / 126 |
| 20.0.4 | 8.2 | emtvabe correspondence | ✅ 128 / 128 |
| 21.0.1 | 8.1 | emtvabe correspondence | ✅ 128 / 128 |
| 22.0.4 | 8.1 | emPeppol table + emtvabe | ✅ 128 / 128 |
| 23.0.2 | 8.2 | emPeppol table + emtvabe (upgrade to 24 simulated) | ✅ 128 / 128 |
| 24.0.0-beta | 8.2 | core column `einvoice_vatex` | ✅ 125 / 125 |
| 25.0.0-beta | 8.3 | core column `einvoice_vatex` | ✅ 125 / 125 |

On 23.0.2 the test is an update 1.0.0 → 1.1.0 of an existing installation (automatic migration). 24.0.0 final was not available at release time: tested on the beta. The number of checks depends on the version (PDF models present, core VATEX column or simulation of its addition).

## Known limitations

- Based on **invoices** (invoice date), not on the general ledger. Operations
  without an invoice in Dolibarr go through adjustments.
- **Not supported**: mixed taxable persons (pro rata), VAT units, margin
  scheme, travel agencies, agricultural and flat-rate schemes, OSS, special
  return 629, customs value of imports (the supplier invoice is used; adjust
  if needed), revisions of deductions on capital goods, Belgian cash discount,
  expense reports.
- **Situation invoices** are taken as they are, with a warning.
- **Abandoned invoices** are left out, like in the core VAT reports, with a
  warning; under Belgian law a validated invoice is cancelled by a credit note.
- Late documents are tracked from the **first period closed in the module**:
  a document dated before it and validated later is not picked up.
- **Due dates**: official dates are shipped for 2025-2026; later dates are
  computed (holidays not taken into account) and flagged "to check".
- **Default deductible shares** of the purchase profiles (cars 50 %,
  restaurant 0 %) are usual values to confirm with your accountant.
- The **6 % renovation mention** follows rubric XXXI of table A of RD no. 20
  as amended in 2021-2022; no consolidated text of RD no. 20 is published, so
  later amendments were not checked one by one. The **triangular sale** mention
  cites the directive (articles 141 and 197) without a fixed legal wording.
- The XML files were validated against the official XSD; a first upload on
  the Intervat **test environment** is recommended before your first real
  filing.
- No direct filing through the Intervat API (reserved to registered software
  publishers): you upload the file yourself.

## Privacy

The module makes no network call of its own. When Dolibarr checks for updates
(Setup > Modules > "Check for updates", or on its own when
`CHECKLASTVERSION_EXTERNALMODULE` is enabled), it reads the latest version from
e-dem.com. Since version 1.1.1, this update check sends anonymous statistics: the
version of the module, of Dolibarr and of PHP (major.minor), production or
development mode, and an installation identifier hashed one way (SHA-256 of the
`instance_unique_id` of Dolibarr, which never leaves your server). No company
name, e-mail, address of your Dolibarr, host name or path is sent, and e-dem.com
keeps only a shortened IP prefix. Nothing is sent outside an update check. See
the [privacy policy of e-dem.com](https://www.e-dem.com/en/politique-confidentialite).

## Contributing, support

Issues and pull requests are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md).
Security issues: see [SECURITY.md](SECURITY.md).

Commercial support, installation and custom development:
[E-dem](https://www.e-dem.com/en/produits/emtvabe), Dolibarr integrator in
Belgium.

## License and author

GPL v3 or later — see [LICENSE](LICENSE).
Morgan Demoulin — [E-dem](https://www.e-dem.com/fr/produits/emtvabe).
The XML schemas in `xsd/` are published by the Belgian FPS Finance (see
[xsd/README.md](xsd/README.md)).
