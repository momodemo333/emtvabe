# emtvabe — user guide

> emtvabe helps you prepare your VAT returns; you and your accountant remain
> responsible for the classification, the amounts and the filing. Not
> affiliated with the Belgian FPS Finance.

## 1. Getting started

1. **Company** (Home > Setup > Company): country Belgium, valid VAT number
   (modulo 97 check), e-mail and phone (used in the Intervat files; can be
   changed in the module setup).
2. **Module setup** (Billing > Belgian VAT > Setup):
   - scheme: normal or franchise (franchise: no periodic return; the franchise
     mention is printed and the client listing carries the turnover);
   - periodicity of the return (initialised from the core setting "VAT return
     periodicity") and of the intra-community listing;
   - **ET 14000** authorisation (import VAT deferred to the return);
   - **regularisation of credit notes on reverse-charged purchases** (grids 61
     and 62; otherwise the administrative tolerance applies when the VAT was
     fully deductible);
   - printing of the VAT mentions on invoices.
3. **Purchase profiles** (Purchase profiles tab): grid and deductible share of
   each profile. Shipped values, to confirm with your accountant:

   | Profile | Grid | Deductible share |
   |---|---|---|
   | Goods for resale, raw and consumable materials | 81 | 100 % |
   | Services and miscellaneous goods | 82 | 100 % |
   | Capital goods | 83 | 100 % |
   | Car: costs and fuel | 82 | 50 % |
   | Car: purchase | 83 | 50 % |
   | Restaurant and reception | 82 | 0 % |
   | Not deductible | 82 | 0 % |
   | Not declared (salaries, taxes, fines…) | — | line ignored |

   The profile of a purchase line is chosen **on the line** (Belgian VAT tab
   of the supplier invoice), **on the product** or **on the supplier** (field
   "VAT purchase profile"); by default: goods for a product line, services for
   a service line. Supplier invoices seldom have a product: use the **Supplier
   purchase profiles** screen, sorted by amount purchased.
4. **Foreign suppliers charging VAT**: state on their card whether they charge
   foreign VAT (non-deductible cost, the default) or Belgian VAT (supplier
   registered in Belgium).

## 2. VAT codes and VATEX codes of the lines

For sales at 0 %, the module first relies on the **VAT code** of the line
(dictionary of rates): `INTRA`, `EXPORT`, `REVERSE`, `EXEMPT`. These codes are
created on activation when missing (same values as the emPeppol module). Use
them on your 0 % lines: the return, the mentions and the e-invoice benefit.

Each VAT code may also carry a **VATEX code** (exemption code of e-invoicing,
CEF list: `VATEX-EU-IC`, `VATEX-EU-AE`, `VATEX-EU-G`, `VATEX-EU-132`…). The
module looks for it in this order:

1. the column **einvoice_vatex** of the rate dictionary (Dolibarr 24 and
   later: Setup > Dictionaries > VAT rates);
2. the **exemption code of the company** (Setup > Company), for lines at 0 %
   without code of a seller under the franchise scheme;
3. the correspondence table of **emPeppol**, when installed;
4. the **correspondence of emtvabe** (Setup > VATEX codes), editable.

A VATEX code is therefore enough to classify a VAT code of your own (e.g.
`0 % (AEX)` with `VATEX-EU-AE`: co-contractor). On Dolibarr 24 and later, the
**VATEX codes** tab offers to copy the known codes to the dictionary, after a
preview: only empty rates are filled. To change the reason of a code already
used, create a new code instead: the reason of older invoices would be
computed again.

## 3. Classification of sales

The first matching case wins.

| # | Condition | Operation | Grids |
|---|---|---|---|
| 1 | Title line or no amount; credit note used as a discount | not declared | — |
| 2 | Classification forced on the **line** | as chosen | — |
| 2b | Default classification of the invoice "Not declared" | not declared | — |
| 3 | Rate 6, 12 or 21 % | sale in Belgium | 01 / 02 / 03 + VAT in 54 |
| 3b | Other rate | **blocking alert** (OSS or error) | — |
| 3c | 0 %, **default classification of the invoice**, VAT code compatible or empty | as chosen | — |
| 4 | Code `INTRA` | intra-community supply (goods) / service | 46 / 44 |
| 5 | Code `EXPORT` | export (goods) / service outside the EU | 47 |
| 6 | Code `REVERSE` | Belgian customer: co-contractor; EU customer: intra-community service; outside the EU: 47 | 45 / 44 / 47 |
| 7 | Code `EXEMPT` | exemption art. 44 (warning) | 00 |
| 8 | 0 %, EU customer with VAT number | intra-community supply or service | 46 / 44 |
| 9 | 0 %, EU customer without number | **blocking alert** | — |
| 10 | 0 %, customer outside the EU | export or service outside the EU | 47 |
| 11 | 0 %, Belgian customer without code | **blocking alert**: choose (co-contractor, zero rate, exemption, not declared) | — |

**Default of the invoice, override per line.** The default classification of
the invoice (Belgian VAT tab) only applies to its lines at 0 %: a taxed line
always keeps its rate. It is mostly useful when a line follows another one:
shipping costs of an intra-community supply are a service in Dolibarr, but
follow the supply of the goods (grid 46, code L of the listing) when the
invoice is classified "Intra-community supply". A line whose VAT code says
something else (e.g. `EXEMPT` on an intra-community invoice) keeps its code,
with a warning; force it on the line if intended. A credit note without its
own classification takes the one of the invoice it corrects. Since version
1.1.0 this default no longer reaches taxed lines: the setup lists the invoices
of periods not closed that are concerned.

Other classifications available by forcing: Belgian zero rate (00),
triangular ABC sale (46, code T of the listing).

**Credit notes issued**: never deducted from grids 01 to 47. Base in **49**
(or **48** when the original operation was in 44 or 46), VAT in **64**.

**Negative lines in an ordinary invoice** (discount, deduction of a deposit)
lower the taxable amount of that invoice (art. 28, 2° of the VAT Code) and net
the same grids; they do not go to 49. A deposit invoice is declared at its
date; the final invoice deducting it only declares the balance.

## 4. Classification of purchases

| # | Condition | Operation | Grids (G = grid of the profile, d = deductible share) |
|---|---|---|---|
| 1 | Forced classification | as chosen | — |
| 2 | Profile "Not declared" | ignored | — |
| 3 | Belgian supplier, VAT invoiced | purchase with Belgian VAT | G += net + (1−d) × VAT; 59 += d × VAT |
| 4 | Belgian supplier, 0 %, reverse charge (invoice flag or code `REVERSE`) | co-contractor | G; 87 += net; 56 += computed VAT; 59 += d × computed VAT |
| 5 | Belgian supplier, 0 % | purchase without VAT (warning unless code `EXEMPT`) | G += net |
| 6 | Foreign supplier with VAT | foreign VAT (cost) or Belgian VAT, as set on its card | G += gross, or as case 3 |
| 7 | EU supplier, 0 %, goods | intra-community acquisition | G; 86; 55; 59 |
| 8 | EU supplier, 0 %, service | intra-community service received | G; 88; 55; 59 |
| 9 | Non-EU supplier, 0 %, service | service from outside the EU | G; 87; 56; 59 |
| 10 | Non-EU supplier, 0 %, goods | import: with ET 14000 → 87, 57, 59; otherwise base in G and a warning (add the VAT paid at customs in 59 with an adjustment) | |
| — | Supplier country unknown | **blocking alert** | — |

**Reverse-charged VAT**: Dolibarr does not store it (lines at 0 %); the module
computes it at the rate forced on the line, else the product rate, else the
profile rate, else **21 %**.

**Credit notes received**: deducted from the grid of the profile (and from 86,
87 or 88), and shown in **85** (or **84** for 86 and 88) with the VAT in
**63**. A grid that would become negative is set to zero and the rest is
**carried over** to the next return. On a reverse-charged purchase, the
original VAT is not lowered: without the option nothing is regularised
(tolerance when the VAT was fully deductible); with the option, or when the
deduction was partial, regularisation in 61 and 62.

## 5. Rounding

Line amounts are summed as stored, then **rounded once per grid**; 71 and 72
are computed on the rounded grids. Grid 54 holds the VAT invoiced (not
base × rate).

## 6. Filing

1. **Billing > Belgian VAT > Periodic returns**, choose the period.
2. **Alerts** tab: blocking alerts prevent the XML file. Each alert links to
   the invoice (Belgian VAT tab) to correct or force the classification.
   Warnings (Intervat checks, Belgian purchases without VAT, foreign suppliers
   charging VAT…) are to be checked.
3. **Detail** tab: every line retained, filterable by grid, with the rule
   applied.
4. **Adjustments** tab: grid, signed amount, mandatory reason. For VAT paid at
   customs, revisions, operations outside Dolibarr.
5. **Files** tab: refund request (if 72), nil client listing (last period of
   the year), **Intervat XML**, PDF and CSV for the accountant. In Intervat:
   upload the XML file, then "Sign and submit". The file name has no accent
   (`TVA_BE0123456749_2026Q4.xml`).
6. After filing, **close the period** (button of the Grids tab), with the
   reference of the receipt if you have it.

## 7. After closing

- The period is **frozen**: a snapshot keeps every line declared.
- An invoice validated later with a date in a filed period goes to the
  **first open period** ("Late" badge).
- When a declared invoice changes (amount, classification, deletion,
  replacement), the **Alerts** tab of the first open period shows the
  difference per grid; "Carry the differences as adjustments" creates the
  matching adjustments. An output or tax grid is never lowered: a lower
  output base goes to 49 (48 for 44 and 46), less tax due goes to 62, a lower
  deduction goes to 61. These regularisation adjustments cannot be deleted one
  by one: reopen the original return if needed. The intra-community listing of
  the period carries the matching correction lines. A period with pending differences cannot be closed.
- Negative carry-overs of grids 81 to 88 go to the next period.
- **Reopening** a period (only the latest closed one) needs a reason. After the
  due date, only an administrator can reopen (a return can no longer be
  replaced after its due date). The XML of a reopened return carries the
  Intervat reference of the return it replaces, if you entered it. The
  regularisations it had carried to the next period are deleted, as it is
  computed again.

## 8. Intra-community listing

**Billing > Belgian VAT > Intra-community listing**: one line per customer and
per code (L supplies, T triangular, S services). A credit note on an invoice
of an earlier period, or a late invoice, becomes a correction line with the
corrected period. No nil listing. The country prefix comes from the VAT number
(Greece: `EL`).

## 9. Annual client listing

**Billing > Belgian VAT > Annual client listing**: customers with a Belgian VAT
number, total for the year above € 250 excl. VAT (a customer with a credit
note on an earlier year is always included). Belgian business customers
without a VAT number above € 250 are reported. Due: 31 March of the following
year. If you have no client to report, tick "nil client listing" in the last
return of the year.

## 10. Invoice mentions

Added at the bottom of the PDF invoice, whatever the model, in the customer's
language. French and Dutch texts are the legal ones (art. 5 and 20 of RD
no. 1, rubric XXXI of table A of RD no. 20); English texts are translations
(only French, Dutch and German are legally binding). When an invoice carries **several reasons** (e.g. an intra-community supply
and an intra-community service), each mention is numbered and shows the
taxable amount it covers: "(1) Taxable amount 4,200.00 € — …", as art. 5,
§ 1, 8° of RD no. 1 requires. An invoice with one reason keeps its single
mention. The e-invoice accepts only one exemption reason per category: two
different exemption reasons on one invoice give a warning.

The **Belgian VAT** tab also shows, for each line, the VAT category and the
VATEX code the e-invoice should carry, derived from the classification
retained (an intra-community service is in category AE).

Texts can be changed
(Setup > Invoice mentions). Nothing is written to the database: the mention is
computed again at each PDF generation. The **Belgian VAT** tab of the invoice
shows the mention that will be printed.
