<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 *
 * Demo data for manual and browser tests (screenshots): data set A of the
 * study as real invoices dated in Q4 2019, on fictitious third parties
 * "TEST-TVA …". Invoices are created as drafts then flagged validated with a
 * reference TEST-TVA-… (no number of the invoice numbering is used).
 *
 * Usage (inside the web container, as www-data):
 *   php custom/emtvabe/tests/Integration/demo_fixtures.php --create
 *   php custom/emtvabe/tests/Integration/demo_fixtures.php --purge
 *
 * --purge deletes every TEST-TVA invoice, line, third party, generated PDF and
 * the emtvabe returns of 2019 and 2020. Use on a test instance only.
 */

if (php_sapi_name() !== 'cli') {
	exit(1);
}
$_SERVER['SERVER_NAME'] = 'localhost';
define('NOSESSION', 1);
define('NOREQUIREMENU', 1);
define('NOLOGIN', 1);
require (getenv('DOL_HTDOCS') ?: '/var/www/html') . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
dol_include_once('/emtvabe/lib/emtvabe.lib.php');

$user = new User($db);
$res = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1");
$user->fetch((int) $db->fetch_object($res)->rowid);
$user->loadRights();

function purge($db)
{
	global $conf;
	$p = MAIN_DB_PREFIX;
	$db->begin();
	$ok = true;
	$q = function ($sql) use ($db, &$ok) {
		if (!$db->query($sql)) {
			echo "SQL error: " . $db->lasterror() . "\n";
			$ok = false;
		}
	};
	$q("DELETE FROM {$p}emtvabe_declaration_line WHERE fk_declaration IN (SELECT rowid FROM {$p}emtvabe_declaration WHERE period_year IN (2019, 2020))");
	$q("DELETE FROM {$p}emtvabe_declaration_grid WHERE fk_declaration IN (SELECT rowid FROM {$p}emtvabe_declaration WHERE period_year IN (2019, 2020))");
	$q("DELETE FROM {$p}emtvabe_adjustment WHERE fk_declaration IN (SELECT rowid FROM {$p}emtvabe_declaration WHERE period_year IN (2019, 2020))");
	$q("DELETE FROM {$p}emtvabe_event WHERE fk_declaration IN (SELECT rowid FROM {$p}emtvabe_declaration WHERE period_year IN (2019, 2020))");
	$q("DELETE FROM {$p}emtvabe_declaration WHERE period_year IN (2019, 2020)");
	$q("DELETE FROM {$p}emtvabe_event WHERE fk_declaration IS NULL AND code IN ('XML_ICO', 'XML_LK') AND (label LIKE '%2019%' OR label LIKE '%2020%')");
	$refs = array();
	$r = $db->query("SELECT ref FROM {$p}facture WHERE ref LIKE 'TEST-TVA-%' OR ref LIKE '(PROV%' AND fk_soc IN (SELECT rowid FROM {$p}societe WHERE nom LIKE 'TEST-TVA %')");
	while ($r && ($o = $db->fetch_object($r))) {
		$refs[] = $o->ref;
	}
	$q("UPDATE {$p}facture SET fk_facture_source = NULL WHERE fk_soc IN (SELECT rowid FROM {$p}societe WHERE nom LIKE 'TEST-TVA %')");
	$q("UPDATE {$p}facture_fourn SET fk_facture_source = NULL WHERE fk_soc IN (SELECT rowid FROM {$p}societe WHERE nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}facturedet_extrafields WHERE fk_object IN (SELECT d.rowid FROM {$p}facturedet d JOIN {$p}facture f ON f.rowid = d.fk_facture JOIN {$p}societe s ON s.rowid = f.fk_soc WHERE s.nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}facturedet WHERE fk_facture IN (SELECT f.rowid FROM {$p}facture f JOIN {$p}societe s ON s.rowid = f.fk_soc WHERE s.nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}facture_extrafields WHERE fk_object IN (SELECT f.rowid FROM {$p}facture f JOIN {$p}societe s ON s.rowid = f.fk_soc WHERE s.nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}element_element WHERE (sourcetype = 'facture' AND fk_source IN (SELECT f.rowid FROM {$p}facture f JOIN {$p}societe s ON s.rowid = f.fk_soc WHERE s.nom LIKE 'TEST-TVA %')) OR (targettype = 'facture' AND fk_target IN (SELECT f.rowid FROM {$p}facture f JOIN {$p}societe s ON s.rowid = f.fk_soc WHERE s.nom LIKE 'TEST-TVA %'))");
	$q("DELETE FROM {$p}facture WHERE fk_soc IN (SELECT rowid FROM {$p}societe WHERE nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}facture_fourn_det_extrafields WHERE fk_object IN (SELECT d.rowid FROM {$p}facture_fourn_det d JOIN {$p}facture_fourn f ON f.rowid = d.fk_facture_fourn JOIN {$p}societe s ON s.rowid = f.fk_soc WHERE s.nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}facture_fourn_det WHERE fk_facture_fourn IN (SELECT f.rowid FROM {$p}facture_fourn f JOIN {$p}societe s ON s.rowid = f.fk_soc WHERE s.nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}facture_fourn_extrafields WHERE fk_object IN (SELECT f.rowid FROM {$p}facture_fourn f JOIN {$p}societe s ON s.rowid = f.fk_soc WHERE s.nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}facture_fourn WHERE fk_soc IN (SELECT rowid FROM {$p}societe WHERE nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}societe_extrafields WHERE fk_object IN (SELECT rowid FROM {$p}societe WHERE nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}societe_remise_except WHERE fk_soc IN (SELECT rowid FROM {$p}societe WHERE nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}actioncomm WHERE fk_soc IN (SELECT rowid FROM {$p}societe WHERE nom LIKE 'TEST-TVA %')");
	$q("DELETE FROM {$p}societe WHERE nom LIKE 'TEST-TVA %'");
	if (!$ok) {
		$db->rollback();
		return false;
	}
	$db->commit();
	$svc = new EmtvabeDeclarationService($db);
	foreach (array('declarations', 'intracom', 'clientlisting') as $sub) {
		foreach ((array) glob($svc->outputDir() . '/' . $sub . '/*_20{19,20}*.xml', GLOB_BRACE) as $file) {
			@unlink($file);
		}
	}
	foreach ($refs as $ref) {
		$dir = $conf->facture->dir_output . '/' . dol_sanitizeFileName($ref);
		if ($ref !== '' && is_dir($dir)) {
			dol_delete_dir_recursive($dir);
		}
	}
	return true;
}

if (in_array('--purge', $argv, true)) {
	echo purge($db) ? "purged\n" : "purge failed\n";
	exit(0);
}
if (!in_array('--create', $argv, true)) {
	echo "Usage: --create | --purge\n";
	exit(1);
}

$r = $db->query("SELECT COUNT(*) as n FROM " . MAIN_DB_PREFIX . "facture WHERE datef >= '2019-01-01' AND datef <= '2020-12-31'");
$r2 = $db->query("SELECT COUNT(*) as n FROM " . MAIN_DB_PREFIX . "facture_fourn WHERE datef >= '2019-01-01' AND datef <= '2020-12-31'");
if ((int) $db->fetch_object($r)->n + (int) $db->fetch_object($r2)->n > 0) {
	echo "There are already invoices in 2019-2020: purge first or use another instance\n";
	exit(2);
}

function country($code)
{
	global $db;
	$r = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "c_country WHERE code = '" . $db->escape($code) . "'");
	return (int) $db->fetch_object($r)->rowid;
}
function soc($name, $country, $vat, $lang = '', $private = false)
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
	$s->default_lang = $lang;
	if ($private) {
		$r = $db->query("SELECT id FROM " . MAIN_DB_PREFIX . "c_typent WHERE code = 'TE_PRIVATE'");
		$s->typent_id = (int) $db->fetch_object($r)->id;
	}
	if ($s->create($user) <= 0) {
		echo "Third party $name: " . $s->error . "\n";
		exit(3);
	}
	return (int) $s->id;
}
function flagValidated($table, $id, $ref)
{
	global $db, $user;
	$db->query("UPDATE " . MAIN_DB_PREFIX . $table . " SET ref = '" . $db->escape($ref) . "', fk_statut = 1, date_valid = '" . $db->idate(dol_now()) . "', fk_user_valid = " . (int) $user->id . " WHERE rowid = " . (int) $id);
}
function sale($ref, $socid, $date, array $lines, $type = 0, $source = 0)
{
	global $db, $user;
	$f = new Facture($db);
	$f->socid = $socid;
	$f->date = $date;
	$f->type = $type;
	if ($source) {
		$f->fk_facture_source = $source;
	}
	$f->create($user);
	foreach ($lines as $l) {
		$f->addline($l[0], $l[1], 1, $l[2], 0, 0, 0, 0, '', '', 0, 0, 0, 'HT', 0, $l[3]);
	}
	flagValidated('facture', $f->id, 'TEST-TVA-' . $ref);
	return (int) $f->id;
}
function purchase($ref, $socid, $date, array $lines, $type = 0, $source = 0, $reverse = 0)
{
	global $db, $user;
	$f = new FactureFournisseur($db);
	$f->socid = $socid;
	$f->ref_supplier = 'TEST-TVA-' . $ref;
	$f->date = $date;
	$f->type = $type;
	$f->vat_reverse_charge = $reverse;
	if ($source) {
		$f->fk_facture_source = $source;
	}
	$f->create($user);
	foreach ($lines as $l) {
		$f->addline($l[0], $l[1], $l[2], 0, 0, 1, 0, 0, 0, 0, 0, 0, 'HT', $l[3]);
	}
	flagValidated('facture_fourn', $f->id, 'TEST-TVA-' . $ref);
	return (int) $f->id;
}
function firstLine($table, $fk, $id)
{
	global $db;
	$r = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . $table . " WHERE " . $fk . " = " . (int) $id . " ORDER BY rowid LIMIT 1");
	return (int) $db->fetch_object($r)->rowid;
}

$db->begin();
$S = array(
	'be1' => soc('Dupont Rénovation SRL', 'BE', 'BE0428759497', 'fr_BE'),
	'bepriv' => soc('Jean Martin (particulier)', 'BE', '', 'fr_BE', true),
	'be3' => soc('Bakkerij Peeters BV', 'BE', 'BE0417497106', 'nl_BE'),
	'fr' => soc('Atelier Lyonnais SAS', 'FR', 'FR12345678901', 'fr_FR'),
	'de' => soc('Müller Software GmbH', 'DE', 'DE123456789', 'en_US'),
	'us' => soc('Acme Corp', 'US', '', 'en_US'),
	'be7' => soc('Bouw Janssens NV', 'BE', 'BE0202239951', 'nl_BE'),
	'sbe' => soc('Grossiste Liège SA', 'BE', 'BE0123456749'),
	'snl' => soc('Groothandel Utrecht BV', 'NL', 'NL123456789B01'),
	'sie' => soc('Cloud Services Ltd', 'IE', 'IE1234567T'),
	'sus' => soc('SaaS Inc', 'US', ''),
	'sfr' => soc('Hôtel de Lille', 'FR', 'FR98765432101'),
	'resto' => soc('Restaurant Le Midi', 'BE', 'BE0897223670'),
);
emtvabe_set_extrafield($db, 'societe_extrafields', $S['sfr'], 'emtvabe_supplier_vat', 'foreign');
emtvabe_set_extrafield($db, 'societe_extrafields', $S['resto'], 'emtvabe_profile', 'RESTAURANT');
$d = dol_mktime(12, 0, 0, 11, 15, 2019);
$V1 = sale('V1', $S['be1'], $d, array(array('Conseil et accompagnement', 1000, '21', 1)));
sale('V2', $S['bepriv'], $d, array(array('Fournitures', 200, '6', 0)));
sale('V3', $S['be3'], $d, array(array('Onderhoud', 100, '12', 1)));
$V4 = sale('V4', $S['fr'], $d, array(array('Machines', 2000, '0 (INTRA)', 0)));
sale('V5', $S['de'], $d, array(array('Licence logicielle', 500, '0', 1)));
sale('V6', $S['us'], $d, array(array('Pièces détachées', 800, '0 (EXPORT)', 0)));
sale('V7', $S['be7'], $d, array(array('Travaux de rénovation', 1500, '0 (REVERSE)', 1)));
sale('V8', $S['be1'], $d, array(array('Remise commerciale', 100, '21', 1)), Facture::TYPE_CREDIT_NOTE, $V1);
sale('V9', $S['fr'], $d, array(array('Retour machine', 300, '0 (INTRA)', 0)), Facture::TYPE_CREDIT_NOTE, $V4);
$A1 = purchase('A1', $S['sbe'], $d, array(array('Marchandises', 400, '21', 0)));
purchase('A2', $S['sbe'], $d, array(array('Transport', 300, '21', 1)));
$A3 = purchase('A3', $S['sbe'], $d, array(array('Machine-outil', 2000, '21', 0)));
emtvabe_set_extrafield($db, 'facture_fourn_det_extrafields', firstLine('facture_fourn_det', 'fk_facture_fourn', $A3), 'emtvabe_profile', 'INVEST');
purchase('A4', $S['snl'], $d, array(array('Grondstoffen', 1000, '0', 0)));
purchase('A5', $S['sie'], $d, array(array('Hébergement cloud', 250, '0', 1)));
purchase('A6', $S['sus'], $d, array(array('Abonnement SaaS', 100, '0', 1)));
purchase('A7', $S['sbe'], $d, array(array('Sous-traitance travaux', 600, '0', 1)), 0, 0, 1);
purchase('A8', $S['sbe'], $d, array(array('Retour marchandises', 50, '21', 0)), FactureFournisseur::TYPE_CREDIT_NOTE, $A1);
purchase('A9', $S['resto'], $d, array(array('Repas clients', 100, '12', 1)));
purchase('A10', $S['sfr'], $d, array(array('Nuitée', 200, '10', 1)));
// A sale that needs a decision (blocking alert) in Q3 2019.
sale('V10', $S['be1'], dol_mktime(12, 0, 0, 8, 20, 2019), array(array('Débours', 120, '0', 1)));
$db->commit();
echo "created: data set A in 2019-Q4 (expected grid 72 = 343.50), one blocking line in 2019-Q3\n";
