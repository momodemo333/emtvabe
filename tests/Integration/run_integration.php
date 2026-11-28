<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 *
 * Integration tests of emtvabe against a real Dolibarr database.
 *
 * Usage (inside the web container, module enabled):
 *   php custom/emtvabe/tests/Integration/run_integration.php --rollback
 *
 * --rollback (default and recommended) runs everything in one transaction
 * rolled back at the end: invoices are created and validated in 2020 (a year
 * with no data), periods are closed and reopened, then everything vanishes.
 * Validated invoice numbers are rolled back with the transaction.
 * Exit code 0 when every check passes.
 */

if (php_sapi_name() !== 'cli') {
	exit(1);
}
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['DOCUMENT_ROOT'] = '/var/www/html';
$_SERVER['REQUEST_URI'] = '';
define('NOSESSION', 1);
define('NOREQUIREMENU', 1);
define('NOLOGIN', 1);
$htdocs = getenv('DOL_HTDOCS') ?: '/var/www/html';
require $htdocs . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/discount.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/hookmanager.class.php';
dol_include_once('/emtvabe/class/emtvabedeclarationservice.class.php');
dol_include_once('/emtvabe/class/actions_emtvabe.class.php');
dol_include_once('/emtvabe/lib/emtvabe.lib.php');

$user = new User($db);
$res = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1");
$user->fetch((int) $db->fetch_object($res)->rowid);
if (method_exists($user, "loadRights")) {
	$user->loadRights();
} else {
	$user->getrights(); // Dolibarr < 19
}
$langs->setDefaultLang('fr_BE');
$langs->loadLangs(array('main', 'bills', 'emtvabe@emtvabe'));
$mysoc->setMysoc($conf);

if (!isModEnabled('emtvabe')) {
	echo "Module emtvabe is not enabled\n";
	exit(2);
}

$GLOBALS['nbok'] = 0;
$GLOBALS['fails'] = array();
$GLOBALS['section'] = '';
function section($t)
{
	$GLOBALS['section'] = $t;
	echo "\n== " . $t . "\n";
}
function check($name, $cond, $detail = '')
{
	if ($cond) {
		$GLOBALS['nbok']++;
		echo "  ok   " . $name . "\n";
	} else {
		$GLOBALS['fails'][] = $GLOBALS['section'] . ' / ' . $name . ($detail !== '' ? ' — ' . $detail : '');
		echo "  FAIL " . $name . ($detail !== '' ? ' — ' . $detail : '') . "\n";
	}
}
function approx($a, $b, $eps = 0.005)
{
	return abs((float) $a - (float) $b) <= $eps;
}
function country($code)
{
	global $db;
	$r = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "c_country WHERE code = '" . $db->escape($code) . "'");
	return (int) $db->fetch_object($r)->rowid;
}
function soc($name, $country, $vat, $private = false)
{
	global $db, $user;
	$s = new Societe($db);
	$s->name = 'TEST-TVA ' . $name;
	$s->client = 1;
	$s->fournisseur = 1;
	$s->code_client = -1;
	$s->code_fournisseur = -1;
	$s->country_id = country($country);
	$s->tva_intra = $vat;
	$s->tva_assuj = $vat !== '' ? 1 : 0;
	if ($private) {
		$r = $db->query("SELECT id FROM " . MAIN_DB_PREFIX . "c_typent WHERE code = 'TE_PRIVATE'");
		$s->typent_id = (int) $db->fetch_object($r)->id;
	}
	if ($s->create($user) <= 0) {
		echo "Third party $name: " . $s->error . ' ' . implode(',', (array) $s->errors) . "\n";
		exit(3);
	}
	return (int) $s->id;
}
function d($y, $m, $day)
{
	return dol_mktime(12, 0, 0, $m, $day, $y);
}
/**
 * Customer invoice with lines [label, price, rate("21" or "0 (INTRA)"), product_type], validated.
 */
function sale($socid, $date, array $lines, $type = 0, $source = 0, $validate = true)
{
	global $db, $user;
	$f = new Facture($db);
	$f->socid = $socid;
	$f->date = $date;
	$f->type = $type;
	if ($source) {
		$f->fk_facture_source = $source;
	}
	if ($f->create($user) <= 0) {
		echo "Sale: " . $f->error . "\n";
		exit(4);
	}
	foreach ($lines as $l) {
		$f->addline($l[0], $l[1], 1, $l[2], 0, 0, 0, 0, '', '', 0, 0, 0, 'HT', 0, $l[3]);
	}
	if ($validate && $f->validate($user) <= 0) {
		echo "Sale validate: " . $f->error . "\n";
		exit(4);
	}
	$f->fetch($f->id);
	return $f;
}
function purchase($socid, $date, array $lines, $type = 0, $source = 0, $reverse = 0, $validate = true)
{
	global $db, $user;
	static $n = 0;
	$n++;
	$f = new FactureFournisseur($db);
	$f->socid = $socid;
	$f->ref_supplier = 'TEST-TVA-' . $n . '-' . dol_now();
	$f->date = $date;
	$f->type = $type;
	$f->vat_reverse_charge = $reverse;
	if ($source) {
		$f->fk_facture_source = $source;
	}
	if ($f->create($user) <= 0) {
		echo "Purchase: " . $f->error . "\n";
		exit(5);
	}
	foreach ($lines as $l) {
		$f->addline($l[0], $l[1], $l[2], 0, 0, 1, 0, 0, 0, 0, 0, 0, 'HT', $l[3]);
	}
	if ($validate && $f->validate($user) <= 0) {
		echo "Purchase validate: " . $f->error . "\n";
		exit(5);
	}
	$f->fetch($f->id);
	return $f;
}
function firstLineId($obj)
{
	$obj->fetch($obj->id);
	return (int) ($obj->lines[0]->id ?: $obj->lines[0]->rowid);
}

$db->begin();
if (in_array('--as-belgian-company', $argv, true)) {
	// Test instances whose company is not Belgian: a Belgian company for the
	// time of the transaction only (constants are rolled back with it).
	require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
	foreach (array('MAIN_INFO_SOCIETE_COUNTRY' => country('BE') . ':BE:Belgique', 'MAIN_INFO_SOCIETE_NOM' => 'TEST-TVA Société', 'MAIN_INFO_TVAINTRA' => 'BE0400000086',
		'MAIN_INFO_SOCIETE_MAIL' => 'test@example.com', 'MAIN_INFO_SOCIETE_TEL' => '+3220000000', 'FACTURE_TVAOPTION' => '1', 'EMTVABE_PERIODICITY' => 'Q', 'EMTVABE_REGIME' => 'normal') as $k => $v) {
		dolibarr_set_const($db, $k, $v, 'chaine', 0, '', $conf->entity);
		$conf->global->$k = $v;
	}
	unset($conf->global->MAIN_INFO_SOCIETE_VAT_EXEMPTION_CODE);
	$mysoc->setMysoc($conf);
	echo "(Belgian test company set for the transaction)\n";
}
$svc = new EmtvabeDeclarationService($db);

section('Setup');
$problems = EmtvabeDeclarationService::setupProblems();
check('company is Belgian with a valid VAT number', empty($problems), implode(',', $problems));
check('periodicity is quarterly', EmtvabeDeclarationService::settings()['periodicity'] === 'Q');
$empty = $svc->compute(new EmtvabePeriod('Q', 2020, 4));
check('2020-Q4 is empty before the test', empty($empty['items']), count($empty['items']) . ' lines');
if (!empty($empty['items'])) {
	$db->rollback();
	exit(6);
}

section('Data set A (Q4 2020): real invoices');
$S = array(
	'be1' => soc('BE assujetti', 'BE', 'BE0428759497'),
	'bepriv' => soc('BE particulier', 'BE', '', true),
	'be3' => soc('BE client 12', 'BE', 'BE0417497106'),
	'fr' => soc('FR', 'FR', 'FR12345678901'),
	'de' => soc('DE', 'DE', 'DE123456789'),
	'us' => soc('US', 'US', ''),
	'be7' => soc('BE cocontractant', 'BE', 'BE0202239951'),
	'sbe' => soc('Fournisseur BE', 'BE', 'BE0123456749'),
	'snl' => soc('Fournisseur NL', 'NL', 'NL123456789B01'),
	'sie' => soc('Fournisseur IE', 'IE', 'IE1234567T'),
	'sus' => soc('Fournisseur US', 'US', ''),
	'sfr' => soc('Hotel FR', 'FR', 'FR98765432101'),
);
emtvabe_set_extrafield($db, 'societe_extrafields', $S['sfr'], 'emtvabe_supplier_vat', 'foreign');
$date = d(2020, 11, 15);
$V1 = sale($S['be1'], $date, array(array('Services', 1000, '21', 1)));
$V2 = sale($S['bepriv'], $date, array(array('Biens', 200, '6', 0)));
$V3 = sale($S['be3'], $date, array(array('Services', 100, '12', 1)));
$V4 = sale($S['fr'], $date, array(array('Biens', 2000, '0 (INTRA)', 0)));
$V5 = sale($S['de'], $date, array(array('Services', 500, '0', 1)));
$V6 = sale($S['us'], $date, array(array('Biens', 800, '0 (EXPORT)', 0)));
$V7 = sale($S['be7'], $date, array(array('Travaux', 1500, '0 (REVERSE)', 1)));
$V8 = sale($S['be1'], $date, array(array('Avoir services', 100, '21', 1)), Facture::TYPE_CREDIT_NOTE, $V1->id);
$V9 = sale($S['fr'], $date, array(array('Avoir biens', 300, '0 (INTRA)', 0)), Facture::TYPE_CREDIT_NOTE, $V4->id);
$A1 = purchase($S['sbe'], $date, array(array('Marchandises', 400, '21', 0)));
$A2 = purchase($S['sbe'], $date, array(array('Services', 300, '21', 1)));
$A3 = purchase($S['sbe'], $date, array(array('Machine', 2000, '21', 0)));
emtvabe_set_extrafield($db, 'facture_fourn_det_extrafields', firstLineId($A3), 'emtvabe_profile', 'INVEST');
$A4 = purchase($S['snl'], $date, array(array('Biens NL', 1000, '0', 0)));
$A5 = purchase($S['sie'], $date, array(array('Logiciel IE', 250, '0', 1)));
$A6 = purchase($S['sus'], $date, array(array('Service US', 100, '0', 1)));
$A7 = purchase($S['sbe'], $date, array(array('Sous-traitance', 600, '0', 1)), 0, 0, 1);
$A8 = purchase($S['sbe'], $date, array(array('Avoir marchandises', 50, '21', 0)), FactureFournisseur::TYPE_CREDIT_NOTE, $A1->id);
$A9 = purchase($S['sbe'], $date, array(array('Restaurant', 100, '12', 1)));
emtvabe_set_extrafield($db, 'facture_fourn_det_extrafields', firstLineId($A9), 'emtvabe_profile', 'RESTAURANT');
$A10 = purchase($S['sfr'], $date, array(array('Hotel', 200, '10', 1)));
check('credit note lines stored negative', (float) $V8->total_ht < 0 && (float) $A8->total_ht < 0, $V8->total_ht . ' / ' . $A8->total_ht);
check('VAT code stored on the line', $V4->lines[0]->vat_src_code === 'INTRA', (string) $V4->lines[0]->vat_src_code);

$q4 = new EmtvabePeriod('Q', 2020, 4);
$c = $svc->compute($q4);
$expected = array(
	'01' => 200.00, '02' => 100.00, '03' => 1000.00, '44' => 500.00, '45' => 1500.00, '46' => 2000.00, '47' => 800.00,
	'48' => 300.00, '49' => 100.00, '81' => 1350.00, '82' => 1582.00, '83' => 2000.00, '85' => 50.00, '86' => 1000.00,
	'87' => 700.00, '88' => 250.00, '54' => 234.00, '55' => 262.50, '56' => 147.00, '63' => 10.50, '59' => 976.50,
	'64' => 21.00, '72' => 343.50,
);
$grids = array();
foreach ($c['result']['grids'] as $g => $v) {
	$grids[str_pad((string) $g, 2, '0', STR_PAD_LEFT)] = $v;
}
foreach ($expected as $g => $v) {
	check('grid ' . $g . ' = ' . number_format($v, 2, '.', ''), approx($grids[$g] ?? null, $v), (string) ($grids[$g] ?? 'absent'));
}
check('no other grid', count(array_diff(array_keys($grids), array_keys($expected))) === 0, implode(',', array_diff(array_keys($grids), array_keys($expected))));
check('19 lines', count($c['items']) === 19, (string) count($c['items']));
check('no blocking alert', empty($c['blocking']), json_encode(array_column($c['blocking'], 'key')));

section('Intervat XML of the return');
$x = $svc->vatReturnXml($q4, $user);
check('XML valid against the official XSD', empty($x['errors']), implode(' | ', $x['errors']));
check('XML holds grid 72 = 343.50', strpos($x['xml'], '<ns2:Amount GridNumber="72">343.50</ns2:Amount>') !== false);
check('file name', $x['filename'] === EmtvabeIntervatXml::fileName('TVA', $mysoc->tva_intra, '2020-Q4'), $x['filename']);
$rec = $svc->getRecord($q4);
check('sha256 stored', $rec && strlen((string) $rec->xml_sha256) === 64);

section('Intra-community listing and client listing');
$ico = $svc->intraListing($q4);
$lines = array();
foreach ($ico['lines'] as $l) {
	$lines[$l['country'] . $l['number'] . ':' . $l['code']] = $l['amount'];
}
check('ICO: FR L 1700, DE S 500', $lines === array('DE123456789:S' => 500.0, 'FR12345678901:L' => 1700.0), json_encode($lines));
$icoXml = EmtvabeIntervatXml::intraListing(EmtvabeDeclarationService::declarant(), $q4, $ico['lines']);
check('ICO XML valid', empty(EmtvabeXsdValidator::validate($icoXml, 'ICO')));
$lk = EmtvabeListingBuilder::clients($svc->yearItems(2020), 2020);
$cl = array();
foreach ($lk['clients'] as $cc) {
	$cl[$cc['number']] = array($cc['turnover'], $cc['vat']);
}
check('LK: 0428759497 900/189 and 0202239951 1500/0', $cl === array('0202239951' => array(1500.0, 0.0), '0428759497' => array(900.0, 189.0)), json_encode($cl));
$lkXml = EmtvabeIntervatXml::clientListing(EmtvabeDeclarationService::declarant(), 2020, $lk['clients']);
check('LK XML valid', empty(EmtvabeXsdValidator::validate($lkXml, 'LK')));

section('Invoice mentions (PDF hook)');
$out = new Translate('', $conf);
$out->setDefaultLang('fr_BE');
$out->loadLangs(array('main', 'emtvabe@emtvabe'));
$m = ActionsEmtvabe::mentionsOf($db, $V7->id, $out);
check('cocontractant: long mention of art. 20 AR n° 1', $m['keys'] === array('COCONTRACTANT') && strpos($m['texts'][0], "Autoliquidation : En l'absence de contestation") === 0, json_encode($m['keys']));
$m = ActionsEmtvabe::mentionsOf($db, $V4->id, $out);
check('intra-community supply mention', $m['keys'] === array('IC_GOODS') && strpos($m['texts'][0], 'art. 39bis') !== false);
$nl = new Translate('', $conf);
$nl->setDefaultLang('nl_BE');
$nl->loadLangs(array('main', 'emtvabe@emtvabe'));
$m = ActionsEmtvabe::mentionsOf($db, $V5->id, $nl);
check('Dutch mention "Btw verlegd" for an intra-community service', $m['keys'] === array('IC_SERVICES') && strpos($m['texts'][0], 'Btw verlegd') === 0, $m['texts'][0] ?? '');
$m = ActionsEmtvabe::mentionsOf($db, $V1->id, $out);
check('no mention on a domestic sale at 21 %', $m['keys'] === array());
emtvabe_set_extrafield($db, 'facture_extrafields', $V2->id, 'emtvabe_mention', 'reno6');
$m = ActionsEmtvabe::mentionsOf($db, $V2->id, $out);
check('renovation 6 % mention on request', $m['keys'] === array('RENO6') && strpos($m['texts'][0], 'Taux de TVA') === 0);

$hook = new ActionsEmtvabe($db);
$action = '';
$conf->global->INVOICE_FREE_TEXT = 'Texte libre existant';
$V7->fetch($V7->id);
$hook->beforePDFCreation(array('object' => $V7, 'outputlangs' => $out), $V7, $action, null);
check('free text gets the mention before the PDF', strpos($conf->global->INVOICE_FREE_TEXT, 'Autoliquidation : ') === 0 && strpos($conf->global->INVOICE_FREE_TEXT, 'Texte libre existant') !== false);
// Another module prepends its own text in between (emRecupel does that).
$conf->global->INVOICE_FREE_TEXT = 'Autre module' . "\n" . $conf->global->INVOICE_FREE_TEXT;
$hook->afterPDFCreation(array('object' => $V7), $V7, $action, null);
check('only our text is removed after the PDF', $conf->global->INVOICE_FREE_TEXT === "Autre module\nTexte libre existant", json_encode($conf->global->INVOICE_FREE_TEXT));
unset($conf->global->INVOICE_FREE_TEXT);

// Dolibarr 24 beta: pdf_octopus uses Form without loading it (CLI only)
require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';
$hook2 = new ActionsEmtvabe($db);
$conf->global->INVOICE_FREE_TEXT = 'Texte libre existant';
$hook2->beforePDFCreation(array('object' => $V7, 'outputlangs' => $out), $V7, $action, null);
// The generation fails: afterPDFCreation is never called. The next PDF cleans up.
$hook2->beforePDFCreation(array('object' => $V1, 'outputlangs' => $out), $V1, $action, null);
check('text left by a failed PDF generation removed at the next one', getDolGlobalString('INVOICE_FREE_TEXT') === 'Texte libre existant', json_encode(getDolGlobalString('INVOICE_FREE_TEXT')));
unset($conf->global->INVOICE_FREE_TEXT);
$models = array_values(array_filter(array('sponge', 'crabe', 'octopus'), function ($m) {
	return is_file(DOL_DOCUMENT_ROOT . '/core/modules/facture/doc/pdf_' . $m . '.modules.php');
}));
echo '  (PDF models: ' . implode(', ', $models) . ")\n";
foreach ($models as $model) {
	$hm = new HookManager($db);
	$hm->initHooks(array('pdfgeneration'));
	$GLOBALS['hookmanager'] = $hm;
	$conf->global->MAIN_DISABLE_PDF_COMPRESSION = 1;
	$V7->fetch($V7->id);
	$file = $conf->facture->dir_output . '/' . dol_sanitizeFileName($V7->ref) . '/' . dol_sanitizeFileName($V7->ref) . '.pdf';
	ActionsEmtvabe::$lastAdded = '';
	$r = $V7->generateDocument($model, $out);
	check('PDF ' . $model . ' generated, hook added the mention', $r > 0 && is_file($file) && strpos(ActionsEmtvabe::$lastAdded, 'Autoliquidation : ') === 0, 'result ' . $r . ' ' . $V7->error . ' ' . implode(',', (array) $V7->errors));
	if (getenv('EMTVABE_KEEP_PDF') && is_file($file)) {
		@copy($file, DOL_DATA_ROOT . '/emtvabe-test-' . $model . '.pdf');
	}
	check('free text restored after ' . $model, getDolGlobalString('INVOICE_FREE_TEXT') === '');
	if (is_file($file)) {
		@unlink($file);
		@rmdir(dirname($file));
	}
}
unset($conf->global->MAIN_DISABLE_PDF_COMPRESSION);

section('Closing Q4 2020, late documents, changes after closing');
$today = '2021-02-01';
check('cannot close while a period is not over', $svc->close(new EmtvabePeriod('Q', 2021, 1), $user, '', '2021-02-01') < 0 && $svc->error === 'EmtvabeErrorPeriodNotOver', $svc->error);
check('close Q4 2020', $svc->close($q4, $user, '', $today) > 0, $svc->error);
$cq4 = $svc->compute($q4);
check('closed return keeps grid 72 = 343.50', !empty($cq4['closed']) && approx($cq4['result']['grids']['72'] ?? 0, 343.50));
$snap = $db->query("SELECT COUNT(DISTINCT source_type, fk_source_line) as n FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line WHERE fk_declaration = " . (int) $svc->getRecord($q4)->rowid);
check('snapshot holds the 19 lines', (int) $db->fetch_object($snap)->n === 19);

$q1 = new EmtvabePeriod('Q', 2021, 1);
check('Q1 2021 is the first open period', $svc->isFirstOpen($q1));
// G: supplier invoice dated in Q4 2020, validated after closing.
$G = purchase($S['sbe'], d(2020, 12, 10), array(array('Facture reçue tard', 500, '21', 1)));
// Normal Q1 sale.
$Q1s = sale($S['be1'], d(2021, 2, 10), array(array('Services Q1', 1000, '21', 1)));
// I: classification of a frozen line changed (A6 becomes "not declared").
emtvabe_set_extrafield($db, 'facture_fourn_det_extrafields', firstLineId($A6), 'emtvabe_operation', 'P_IGNORE');
$c1 = $svc->compute($q1);
$late = array_values(array_filter($c1['items'], function ($it) {
	return $it['fact']->late;
}));
check('late supplier invoice of Q4 2020 is in Q1 2021', count($late) === 1 && $late[0]['fact']->docId === (int) $G->id);
check('Q1 grids: 03 = 1000, 82 = 500, 59 = 105', approx($c1['result']['grids']['03'] ?? 0, 1000) && approx($c1['result']['grids']['82'] ?? 0, 500) && approx($c1['result']['grids']['59'] ?? 0, 105), json_encode($c1['result']['grids']));
check('one change reported (A6)', count($c1['changes']) === 1 && $c1['changes'][0]['line'] === firstLineId($A6), count($c1['changes']) . '');
$delta = $c1['changes'][0]['delta'] ?? array();
check('delta of A6: 82 -100, 87 -100, 56 -21, 59 -21', approx($delta['82'] ?? 0, -100) && approx($delta['87'] ?? 0, -100) && approx($delta['56'] ?? 0, -21) && approx($delta['59'] ?? 0, -21), json_encode($delta));
check('closing refused while changes are pending', $svc->closeRefusal($q1, $c1, '2021-04-05') === 'EmtvabeErrorPendingChanges');
check('apply changes as adjustments', $svc->applyChanges($q1, $user) === 1, $svc->error);
$c1 = $svc->compute($q1);
check('no change left', empty($c1['changes']));
check('4 adjustments created', count($c1['adjustments']) === 4, (string) count($c1['adjustments']));
// Less reverse-charged VAT due (56) goes to 62, less deduction (59) to 61.
check('regularisation: 82 -100, 87 -100, 62 +21, 61 +21', (function () use ($c1) {
	$a = EmtvabeDeclarationService::adjustmentsByGrid($c1['adjustments']);
	return approx($a['82'] ?? 0, -100) && approx($a['87'] ?? 0, -100) && approx($a['62'] ?? 0, 21) && approx($a['61'] ?? 0, 21) && !isset($a['56']) && !isset($a['59']);
})(), json_encode(EmtvabeDeclarationService::adjustmentsByGrid($c1['adjustments'])));
$manual = $svc->addAdjustment($q1, '59', 10, 'TVA payée à la douane (test)', $user);
check('manual adjustment added', $manual > 0, $svc->error);
check('manual adjustment deleted', $svc->deleteAdjustment($q1, $manual, $user) === 1);
check('adjustment without reason refused', $svc->addAdjustment($q1, '62', 1, '', $user) < 0);
$c1 = $svc->compute($q1);
check('no blocking alert after correction', empty($c1['blocking']), json_encode(array_column($c1['blocking'], 'key')));
check('87 carried over (100)', approx($c1['result']['carry_out']['87'] ?? 0, 100), json_encode($c1['result']['carry_out']));
$x1 = $svc->vatReturnXml($q1, $user);
check('Q1 XML valid', empty($x1['errors']), implode('|', $x1['errors']));

section('Intra-community listing after a change (I4)');
// V4 (FR, code L, 2000) is re-classified as a triangular sale after closing Q4.
emtvabe_set_extrafield($db, 'facturedet_extrafields', firstLineId($V4), 'emtvabe_operation', 'S_IC_TRIANGULAR');
$pend = $svc->intraListing($q1);
check('listing refused while the change is pending', $pend['pending'] === 1, (string) $pend['pending']);
check('apply the change', $svc->applyChanges($q1, $user) === 1, $svc->error);
$ico1 = $svc->intraListing($q1);
$cl = array();
foreach ($ico1['lines'] as $l) {
	$cl[$l['code'] . ':' . ($l['correcting'] ? $l['correcting']->key() : '')] = $l['amount'];
}
check('ICO Q1: L -2000 and T +2000 correcting Q4 2020', $cl === array('L:2020-Q4' => -2000.0, 'T:2020-Q4' => 2000.0), json_encode($cl));
check('ICO Q1 XML valid', empty(EmtvabeXsdValidator::validate(EmtvabeIntervatXml::intraListing(EmtvabeDeclarationService::declarant(), $q1, $ico1['lines']), 'ICO')));
$adjRegul = array_filter($svc->adjustments((int) $svc->getRecord($q1)->rowid), function ($a) {
	return !empty($a->fk_declaration_source);
});
$one = reset($adjRegul);
check('a regularisation adjustment cannot be deleted alone', $svc->deleteAdjustment($q1, (int) $one->rowid, $user) < 0 && $svc->error === 'EmtvabeErrorRegularizationAdjustment');

section('Supplier credit note used as a discount (B1)');
$cnS = purchase($S['sbe'], d(2021, 2, 1), array(array('Avoir fournisseur', 100, '21', 1)), FactureFournisseur::TYPE_CREDIT_NOTE, $A2->id);
$discS = new DiscountAbsolute($db);
$discS->description = '(CREDIT_NOTE)';
$discS->discount_type = 1;
$discS->fk_soc = $S['sbe'];
$discS->socid = $S['sbe'];
$discS->fk_invoice_supplier_source = $cnS->id;
$discS->amount_ht = 100;
$discS->amount_tva = 21;
$discS->amount_ttc = 121;
$discS->multicurrency_amount_ht = 100;
$discS->multicurrency_amount_tva = 21;
$discS->multicurrency_amount_ttc = 121;
$discS->tva_tx = 21;
$discSId = $discS->create($user);
$before = $svc->compute($q1)['result']['grids'];
$next = purchase($S['sbe'], d(2021, 2, 5), array(array('Services', 1000, '21', 1)), 0, 0, 0, false);
check('discount created', $discSId > 0 && $next->insert_discount($discSId) > 0, $next->error);
$next->fetch($next->id);
$next->validate($user);
$after = $svc->compute($q1)['result']['grids'];
check('59 grows by 210 only (credit note not counted twice)', approx(($after['59'] ?? 0) - ($before['59'] ?? 0), 210), (string) (($after['59'] ?? 0) - ($before['59'] ?? 0)));
check('82 grows by 1000 only', approx(($after['82'] ?? 0) - ($before['82'] ?? 0), 1000), (string) (($after['82'] ?? 0) - ($before['82'] ?? 0)));

section('Deposit invoice (data set H)');
$dep = sale($S['be1'], d(2021, 1, 20), array(array('Acompte', 300, '21', 1)), Facture::TYPE_DEPOSIT);
$disc = new DiscountAbsolute($db);
$disc->description = '(DEPOSIT)';
$disc->fk_soc = $S['be1'];
$disc->socid = $S['be1'];
$disc->fk_facture_source = $dep->id;
$disc->amount_ht = 300;
$disc->amount_tva = 63;
$disc->amount_ttc = 363;
$disc->multicurrency_amount_ht = 300;
$disc->multicurrency_amount_tva = 63;
$disc->multicurrency_amount_ttc = 363;
$disc->tva_tx = 21;
$discId = $disc->create($user);
$final = sale($S['be1'], d(2021, 3, 20), array(array('Solde', 1000, '21', 1)), 0, 0, false);
$final->insert_discount($discId);
$final->fetch($final->id);
$final->validate($user);
$c1 = $svc->compute($q1);
check('deposit + final: 03 = 1000 + 300 + 700 = 2000', approx($c1['result']['grids']['03'] ?? 0, 2000), json_encode($c1['result']['grids']['03'] ?? null));
check('deposit deduction is not a credit note (no 49)', !isset($c1['result']['grids']['49']));
check('54 = 210 + 63 + 147 = 420', approx($c1['result']['grids']['54'] ?? 0, 420), (string) ($c1['result']['grids']['54'] ?? ''));

section('Closing Q1 2021 and carry-over, reopening');
$receipt = '123-' . EmtvabeVatNumber::belgianDigits($mysoc->tva_intra) . '-000001';
check('close Q1 2021', $svc->close($q1, $user, $receipt, '2021-04-05') > 0, $svc->error);
$q2 = new EmtvabePeriod('Q', 2021, 2);
check('Q2 carry-in from Q1 (87 = 100)', approx($svc->carryIn($q2)['87'] ?? 0, 100), json_encode($svc->carryIn($q2)));
check('Q4 2020 cannot be reopened (not the latest)', $svc->reopen($q4, $user, 'test') < 0 && $svc->error === 'EmtvabeErrorNotLatestClosed');
check('reopen needs a reason', $svc->reopen($q1, $user, '') < 0);
$clerk = clone $user;
$clerk->admin = 0;
check('reopen after the due date refused to a non-administrator', $svc->reopen($q1, $clerk, 'test', '2021-06-01') < 0 && $svc->error === 'EmtvabeErrorReopenAfterDue', $svc->error);
check('Q1 2021 reopened before its due date', $svc->reopen($q1, $clerk, 'Erreur de classement', '2021-04-10') > 0, $svc->error);
$xr = $svc->vatReturnXml($q1, $user);
check('XML of the reopened return replaces the filed one', strpos($xr['xml'], '<ns2:ReplacedVATDeclaration>' . $receipt . '</ns2:ReplacedVATDeclaration>') !== false && empty($xr['errors']), implode('|', $xr['errors']));
check('snapshot of Q1 dropped', (int) $db->fetch_object($db->query("SELECT COUNT(*) as n FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line WHERE fk_declaration = " . (int) $svc->getRecord($q1)->rowid))->n === 0);
$ev = array_column($svc->events((int) $svc->getRecord($q1)->rowid), 'code');
check('journal: XML, adjustments, regularisation, closing, reopening', in_array('REOPEN', $ev, true) && in_array('CLOSE', $ev, true) && in_array('REGULARIZE', $ev, true) && in_array('XML', $ev, true), implode(',', $ev));

section('Reopening a return whose differences were carried (I3)');
$nbRegul = function () use ($svc, $q1) {
	return count(array_filter($svc->adjustments((int) $svc->getRecord($q1)->rowid), function ($a) {
		return !empty($a->fk_declaration_source);
	}));
};
check('Q1 holds regularisation adjustments of Q4', $nbRegul() > 0, (string) $nbRegul());
check('Q4 2020 reopened (administrator)', $svc->reopen($q4, $user, 'Correction', '2021-04-10') > 0, $svc->error);
check('its regularisation adjustments are gone from Q1', $nbRegul() === 0, (string) $nbRegul());
$c4 = $svc->compute($q4);
check('Q4 recomputed live: A6 now ignored (87 = 600)', approx($c4['result']['grids']['87'] ?? 0, 600), json_encode($c4['result']['grids']['87'] ?? null));

section('VATEX codes (1.1.0)');
dol_include_once('/emtvabe/class/emtvabevatexsource.class.php');
$hasCore = EmtvabeVatexSource::hasCoreColumn($db);
echo '  (core column llx_c_tva.einvoice_vatex: ' . ($hasCore ? 'yes' : 'no') . ', emPeppol table: ' . (EmtvabeVatexSource::hasEmpeppolTable($db) ? 'yes' : 'no') . ")\n";
check('schema detection matches the Dolibarr version', $hasCore === (version_compare(DOL_VERSION, '24.0.0-alpha', '>=')), DOL_VERSION);
$it4 = null;
foreach ($svc->compute($q4)['items'] as $it) {
	if ($it['fact']->sourceType === 'facture' && $it['fact']->docId === (int) $V4->id) {
		$it4 = $it;
	}
}
check('INTRA line carries VATEX-EU-IC (category K)', $it4 && $it4['fact']->vatex === 'VATEX-EU-IC' && $it4['fact']->vatCategory === 'K' && strpos($it4['code'], 'S_IC_') === 0, $it4 ? $it4['fact']->vatex . '/' . $it4['fact']->vatexSource . '/' . $it4['fact']->vatCategory . '/' . $it4['code'] : 'none');
// A custom 0 % rate "AEX" (created in the transaction) that only VATEX says is a reverse charge
$fkBe = country('BE');
$hasEntity = EmtvabeVatexSource::columnExists($db, 'c_tva', 'entity');
$db->query("INSERT INTO " . MAIN_DB_PREFIX . "c_tva (fk_pays, code, taux, localtax1, localtax1_type, localtax2, localtax2_type, recuperableonly, note, active" . ($hasEntity ? ", entity" : "") . ") VALUES (" . $fkBe . ", 'AEX', 0, '0', '0', '0', '0', 0, 'TEST-TVA', 1" . ($hasEntity ? ", " . (int) $conf->entity : "") . ")");
$aexId = (int) $db->last_insert_id(MAIN_DB_PREFIX . 'c_tva');
check('test rate AEX created', $aexId > 0, $db->lasterror());
$VX = sale($S['be7'], d(2021, 2, 10), array(array('Travaux', 300, '0 (AEX)', 1)));
$qx = new EmtvabePeriod('Q', 2021, 1);
$classOf = function ($inv) use ($db) {
	$s = new EmtvabeDeclarationService($db);
	$c = $s->compute(new EmtvabePeriod('Q', 2021, 1));
	foreach ($c['items'] as $it) {
		if ($it['fact']->sourceType === 'facture' && $it['fact']->docId === (int) $inv->id) {
			return $it;
		}
	}
	return null;
};
$it = $classOf($VX);
check('AEX without VATEX: unclassified (blocking) as before', $it && $it['code'] === '', $it ? $it['code'] : 'none');
if ($hasCore) {
	$db->query("UPDATE " . MAIN_DB_PREFIX . "c_tva SET einvoice_vatex = 'VATEX-EU-AE' WHERE rowid = " . $aexId);
	$it = $classOf($VX);
	check('v24+: einvoice_vatex filled -> co-contractor (grid 45), source core', $it && $it['code'] === EmtvabeClassifier::S_COCONTRACTANT && $it['fact']->vatexSource === 'core', $it ? $it['code'] . '/' . $it['fact']->vatexSource : 'none');
	$m = ActionsEmtvabe::mentionsOf($db, $VX->id, $out);
	check('v24+: the co-contractor mention follows the VATEX code', $m['keys'] === array('COCONTRACTANT'), json_encode($m['keys']));
	$db->query("UPDATE " . MAIN_DB_PREFIX . "c_tva SET einvoice_vatex = NULL WHERE rowid = " . $aexId);
}
$savedMap = getDolGlobalString('EMTVABE_VATEX_MAP');
EmtvabeVatexSource::saveModuleMap($db, array_merge(EmtvabeVatexSource::moduleMap(), array('AEX' => 'VATEX-EU-AE')));
$it = $classOf($VX);
check('emtvabe correspondence AEX -> VATEX-EU-AE: co-contractor, source module', $it && $it['code'] === EmtvabeClassifier::S_COCONTRACTANT && $it['fact']->vatexSource === 'module', $it ? $it['code'] . '/' . $it['fact']->vatexSource : 'none');
if ($hasCore) {
	$prev = EmtvabeVatexSource::fillPreview($db);
	$ids = array_column($prev['fill'], 'rowid');
	check('v24+: fill preview proposes AEX', in_array($aexId, $ids, true), json_encode($prev));
	check('v24+: fill updates AEX only when ticked', EmtvabeVatexSource::fillCoreColumn($db, array($aexId)) === 1);
	check('v24+: fill is idempotent', EmtvabeVatexSource::fillCoreColumn($db, array($aexId)) === 0);
	$it = $classOf($VX);
	check('v24+: after filling, source core', $it && $it['fact']->vatexSource === 'core' && $it['fact']->vatex === 'VATEX-EU-AE');
	$db->query("UPDATE " . MAIN_DB_PREFIX . "c_tva SET einvoice_vatex = 'VATEX-EU-O' WHERE rowid = " . $aexId);
	$prev = EmtvabeVatexSource::fillPreview($db);
	check('v24+: a different core value is a conflict, never overwritten', in_array($aexId, array_column($prev['conflicts'], 'rowid'), true) && EmtvabeVatexSource::fillCoreColumn($db, array($aexId)) === 0);
	$db->query("UPDATE " . MAIN_DB_PREFIX . "c_tva SET einvoice_vatex = NULL WHERE rowid = " . $aexId);
}
// Franchise scheme with the exemption code of the company
$conf->global->EMTVABE_REGIME = 'franchise';
$conf->global->MAIN_INFO_SOCIETE_VAT_EXEMPTION_CODE = 'VATEX-BE-FRANCHISE';
$VF = sale($S['bepriv'], d(2021, 2, 11), array(array('Biens', 80, '0', 0)));
$it = $classOf($VF);
check('franchise: plain 0 % line gets the company code, sale under the franchise', $it && $it['code'] === EmtvabeClassifier::S_FRANCHISE && $it['fact']->vatex === 'VATEX-BE-FRANCHISE' && $it['fact']->vatexSource === 'company', $it ? $it['code'] . '/' . $it['fact']->vatex . '/' . $it['fact']->vatexSource : 'none');
$m = ActionsEmtvabe::mentionsOf($db, $VF->id, $out);
check('franchise: franchise mention', in_array('FRANCHISE', $m['keys'], true), json_encode($m['keys']));
$conf->global->MAIN_INFO_SOCIETE_VAT_EXEMPTION_CODE = 'VATEX-FR-FRANCHISE';
$VD = sale($S['de'], d(2021, 2, 11), array(array('Conseil', 90, '0', 1)));
$it = $classOf($VD);
check('franchise: a B2B service to the EU stays intra-community (company code is a detail only)', $it && $it['code'] === EmtvabeClassifier::S_IC_SERVICES, $it ? $it['code'] : 'none');
$conf->global->EMTVABE_REGIME = 'normal';
unset($conf->global->MAIN_INFO_SOCIETE_VAT_EXEMPTION_CODE);

// Document default + line override (brainstorm § 5.2)
$VI = sale($S['de'], d(2021, 2, 12), array(array('Machine', 4000, '0 (INTRA)', 0), array('Port', 200, '0', 1), array('Maintenance', 600, '0', 1)));
$lid = array();
foreach ($VI->lines as $l) {
	$lid[] = (int) ($l->id ?: $l->rowid);
}
$codesOf = function ($inv) use ($db) {
	$s = new EmtvabeDeclarationService($db);
	$out = array();
	foreach ($s->compute(new EmtvabePeriod('Q', 2021, 1))['items'] as $it) {
		if ($it['fact']->sourceType === 'facture' && $it['fact']->docId === (int) $inv->id) {
			$out[] = $it['code'] . '/' . $it['category'];
		}
	}
	return $out;
};
check('no default: goods 46 (K), services 44 (AE)', $codesOf($VI) === array('S_IC_GOODS/K', 'S_IC_SERVICES/AE', 'S_IC_SERVICES/AE'), json_encode($codesOf($VI)));
emtvabe_set_extrafield($db, 'facture_extrafields', $VI->id, 'emtvabe_operation', 'S_IC_GOODS');
emtvabe_set_extrafield($db, 'facturedet_extrafields', $lid[2], 'emtvabe_operation', 'S_IC_SERVICES');
check('default "intra-community goods": shipping follows the goods, line override kept', $codesOf($VI) === array('S_IC_GOODS/K', 'S_IC_GOODS/K', 'S_IC_SERVICES/AE'), json_encode($codesOf($VI)));
$m = ActionsEmtvabe::mentionsOf($db, $VI->id, $out);
check('two reasons: numbered mentions with their base', count($m['texts']) === 2 && strpos($m['texts'][0], '(1) Base 4') === 0 && strpos($m['texts'][1], '(2) Base 600') === 0, json_encode($m['texts']));
dol_include_once('/emtvabe/class/emtvabeinvoicetax.class.php');
$bd = EmtvabeInvoiceTax::breakdown($db, $VI->id, $out);
$sum = array();
foreach ($bd as $g) {
	$sum[$g['category'] . ' ' . $g['vatex']] = $g['base'];
}
check('API breakdown: K 4200 and AE 600', $sum === array('K VATEX-EU-IC' => 4200.0, 'AE VATEX-EU-AE' => 600.0), json_encode($sum));
$AV = sale($S['de'], d(2021, 2, 20), array(array('Port', -200, '0', 1)), 2, $VI->id);
check('credit note without its own default inherits the one of the invoice', $codesOf($AV) === array('S_IC_GOODS/K'), json_encode($codesOf($AV)));
$VT = sale($S['be1'], d(2021, 2, 13), array(array('Conseil', 100, '21', 1), array('Livres', 50, '0 (EXEMPT)', 0)));
emtvabe_set_extrafield($db, 'facture_extrafields', $VT->id, 'emtvabe_operation', 'S_IC_SERVICES');
check('default of the document never reaches a taxed line (21 % stays in 03)', $codesOf($VT) === array('S_BE_21/S', 'S_EXEMPT_44/E'), json_encode($codesOf($VT)));
$chg = array_column((new EmtvabeDeclarationService($db))->scopeChangeDocuments(), 'id');
check('setup lists the invoice whose result changes with 1.1.0', in_array((int) $VT->id, $chg, true) && !in_array((int) $VI->id, $chg, true), json_encode($chg));

// Review 3, R3: a period closed with the 1.0 rules stays as filed
$svcR = new EmtvabeDeclarationService($db);
emtvabe_set_extrafield($db, 'facture_extrafields', $V1->id, 'emtvabe_operation', 'S_IC_GOODS');
$okClose = $svcR->close($q4, $user, '', '2021-02-01') > 0;
check('Q4 2020 closed again for the frozen-rules test', $okClose, $svcR->error);
if ($okClose) {
	$rec4 = $svcR->getRecord($q4);
	$f1 = $svcR->repo->sales('', '', array(), null, (int) $V1->id)[0];
	// What 1.0 filed: the default of the document on the 21 % line (grid 46)
	$db->query("UPDATE " . MAIN_DB_PREFIX . "emtvabe_declaration_line SET operation_code = 'S_IC_GOODS', line_hash = '" . $db->escape($f1->hash('S_IC_GOODS')) . "'"
		. " WHERE fk_declaration = " . (int) $rec4->rowid . " AND source_type = 'facture' AND fk_source = " . (int) $V1->id);
	$db->query("UPDATE " . MAIN_DB_PREFIX . "emtvabe_declaration SET engine_version = '1.0' WHERE rowid = " . (int) $rec4->rowid);
	$isChanged = function () use ($db, $V1) {
		foreach ((new EmtvabeDeclarationService($db))->changedLines() as $c) {
			if ($c['source_type'] === 'facture' && (int) $c['doc_id'] === (int) $V1->id) {
				return true;
			}
		}
		return false;
	};
	check('closed with 1.0, only the rules changed: not reported (the period stays as filed)', !$isChanged());
	emtvabe_set_extrafield($db, 'facture_extrafields', $V1->id, 'emtvabe_operation', '');
	check('the user removes the default after closing: reported as a change', $isChanged());
	emtvabe_set_extrafield($db, 'facture_extrafields', $V1->id, 'emtvabe_operation', 'S_IC_GOODS');
	$db->query("UPDATE " . MAIN_DB_PREFIX . "emtvabe_declaration SET engine_version = '1.1' WHERE rowid = " . (int) $rec4->rowid);
	check('closed with 1.1: a different code is a change', $isChanged());
	check('Q4 2020 reopened after the test', $svcR->reopen($q4, $user, 'test', '2021-04-10') > 0, $svcR->error);
}
emtvabe_set_extrafield($db, 'facture_extrafields', $V1->id, 'emtvabe_operation', '');
// R2: a reverse-charged supplier invoice keeping its line at 21 %, default of the document
$PR = purchase($S['sbe'], d(2021, 2, 14), array(array('Sous-traitance', 1000, 21, 1)), 0, 0, 1);
emtvabe_set_extrafield($db, 'facture_fourn_extrafields', $PR->id, 'emtvabe_operation', 'P_COCONTRACTANT');
$gr = array();
foreach ((new EmtvabeDeclarationService($db))->compute($qx)['items'] as $it) {
	if ($it['fact']->sourceType === 'facture_fourn' && $it['fact']->docId === (int) $PR->id) {
		foreach ($it['postings'] as $p) {
			$gr[str_pad((string) $p['grid'], 2, '0', STR_PAD_LEFT)] = $p['amount'];
		}
	}
}
check('purchase at 21 % with the default co-contractor: 87 / 56 / 59 as in 1.0', isset($gr['87'], $gr['56'], $gr['59']) && approx($gr['56'], 210), json_encode($gr));

if (!$hasCore) {
	// Dolibarr 23 -> 24: the core adds llx_c_tva.einvoice_vatex. Simulated with a
	// temporary table shadowing llx_c_tva for this connection only (CREATE
	// TEMPORARY ... SELECT does not commit the transaction; ALTER would).
	$ok = $db->query("CREATE TEMPORARY TABLE " . MAIN_DB_PREFIX . "c_tva AS SELECT t.*, CAST(NULL AS CHAR(32)) AS einvoice_vatex FROM " . MAIN_DB_PREFIX . "c_tva AS t");
	EmtvabeVatexSource::resetCache();
	check('upgrade 23 -> 24 simulated: column detected', $ok && EmtvabeVatexSource::hasCoreColumn($db), $db->lasterror());
	$it = $classOf($VX);
	check('after the upgrade, empty column: the emtvabe correspondence still applies (no loss)', $it && $it['code'] === EmtvabeClassifier::S_COCONTRACTANT && $it['fact']->vatexSource === 'module');
	$prev = EmtvabeVatexSource::fillPreview($db);
	$codes = array_column($prev['fill'], 'code');
	sort($codes);
	check('fill preview: AEX, EXEMPT, EXPORT, INTRA, REVERSE', array_values(array_intersect($codes, array('AEX', 'EXEMPT', 'EXPORT', 'INTRA', 'REVERSE'))) === array('AEX', 'EXEMPT', 'EXPORT', 'INTRA', 'REVERSE'), json_encode($codes));
	$n = EmtvabeVatexSource::fillCoreColumn($db, array_column($prev['fill'], 'rowid'));
	check('fill writes the column', $n === count($prev['fill']), (string) $n);
	check('second fill does nothing (idempotent)', EmtvabeVatexSource::fillCoreColumn($db, array_column($prev['fill'], 'rowid')) === 0);
	$it = $classOf($VX);
	check('after filling: source core, same classification', $it && $it['code'] === EmtvabeClassifier::S_COCONTRACTANT && $it['fact']->vatexSource === 'core');
	check('emtvabe correspondence kept', getDolGlobalString('EMTVABE_VATEX_MAP') !== '' && isset(EmtvabeVatexSource::moduleMap()['AEX']));
	$db->query("DROP TEMPORARY TABLE " . MAIN_DB_PREFIX . "c_tva");
	EmtvabeVatexSource::resetCache();
	check('temporary table dropped, real schema back', !EmtvabeVatexSource::hasCoreColumn($db));
}
$conf->global->EMTVABE_VATEX_MAP = $savedMap;
check('transaction still open (nothing committed by the VATEX tests)', $db->transaction_opened > 0, (string) $db->transaction_opened);

section('Multi-company');
$other = new EmtvabeDeclarationService($db, 999);
check('another entity sees nothing', empty($other->compute($q4)['items']) && empty($other->closedRecords()));

$db->rollback();
// Files written outside the transaction: the XML of the test periods.
foreach (array('2020Q4', '2021Q1') as $k) {
	@unlink($svc->outputDir() . '/declarations/' . EmtvabeIntervatXml::fileName('TVA', $mysoc->tva_intra, $k));
}
echo "\n(transaction rolled back)\n";
echo "\n" . $GLOBALS['nbok'] . ' ok, ' . count($GLOBALS['fails']) . " failed\n";
foreach ($GLOBALS['fails'] as $f) {
	echo ' - ' . $f . "\n";
}
exit(empty($GLOBALS['fails']) ? 0 : 1);
