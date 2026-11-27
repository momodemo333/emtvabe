# Contributing to emtvabe

Thanks for your interest! Bug reports, corrections of the VAT rules,
translations and pull requests are welcome.

- **Bugs**: open an issue with your Dolibarr and PHP versions, the steps to
  reproduce, what you expected and what happened. Never paste real customer
  data, VAT numbers or amounts of real returns.
- **VAT rules**: cite the official source (VAT Code, royal decree, notes to
  form 625, FPS Finance page, Intervat technical documentation) for any change
  of a grid, a classification rule or a mention text.
- **Pull requests**: one topic per PR; follow the Dolibarr coding style (tabs,
  `dol_include_once`, `$langs->trans()` with keys in the three language files
  `fr_FR`, `nl_NL`, `en_US`); add or update tests. The business rules live in
  pure classes (`class/emtvabeclassifier`, `emtvabegridmapper`,
  `emtvabecalculator`, `emtvabelistingbuilder`, `emtvabeintervatxml`) tested
  without Dolibarr.

Before submitting:

```bash
composer install
make lint
make test
# on a test Dolibarr instance with the module enabled (database left unchanged):
php tests/Integration/run_integration.php --rollback
```

Version bumps touch four places together: `$this->version` in
`core/modules/modEmtvabe.class.php`, `EmtvabeMigrations::MODULE_VERSION`, the
version literal in `ActionsEmtvabe::printCommonFooter()`, and `VERSION` (plus
`CHANGELOG.md`). `make build-release` refuses to build when they differ.

By contributing, you agree that your contribution is licensed under the
GPL-3.0-or-later.
