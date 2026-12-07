<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    suppliers.php
 * \ingroup emtvabe
 * \brief   Default purchase profile of the suppliers, by amount purchased:
 *          the setting that drives grids 81 / 82 / 83 and the deductible VAT
 *          when supplier invoices have no product.
 */

$res = 0;
if (!$res && file_exists('../main.inc.php')) {
	$res = @include '../main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
dol_include_once('/emtvabe/lib/emtvabe.lib.php');

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('main', 'bills', 'companies', 'emtvabe@emtvabe'));
if (!$user->hasRight('emtvabe', 'prepare')) {
	accessforbidden();
}
emtvabe_refuse_external($user);
// This page lists every supplier and writes their VAT profile.
if (!emtvabe_sees_all_thirdparties($user)) {
	accessforbidden($langs->trans('EmtvabeNeedAllThirdParties'));
}
// Changing the profile of a third party needs the right to modify third parties.
$canEditSuppliers = (bool) $user->hasRight('societe', 'creer');
$year = GETPOSTINT('year') ?: (int) dol_print_date(dol_now(), '%Y');
$onlyMissing = GETPOSTISSET('year') ? GETPOSTINT('missing') : 1;
$action = GETPOST('action', 'aZ09');
$svc = new EmtvabeDeclarationService($db);
$profiles = $svc->profiles();

if ($action === 'save') {
	emtvabe_require_token(true);
	if (!$canEditSuppliers) {
		accessforbidden();
	}
	$n = 0;
	foreach ((array) GETPOST('soc', 'array') as $socid) {
		$socid = (int) $socid;
		$chk = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "societe WHERE rowid = " . $socid . " AND entity IN (" . getEntity('societe') . ")");
		if (!$chk || !$db->num_rows($chk)) {
			continue;
		}
		$p = GETPOST('profile_' . $socid, 'aZ09');
		$v = GETPOST('vat_' . $socid, 'aZ09');
		emtvabe_set_extrafield($db, 'societe_extrafields', $socid, 'emtvabe_profile', isset($profiles[$p]) ? $p : '');
		emtvabe_set_extrafield($db, 'societe_extrafields', $socid, 'emtvabe_supplier_vat', in_array($v, array('foreign', 'belgian'), true) ? $v : '');
		$n++;
	}
	setEventMessages($langs->trans('EmtvabeSuppliersSaved', $n), null);
	header('Location: ' . $_SERVER['PHP_SELF'] . '?year=' . $year . '&missing=' . $onlyMissing);
	exit;
}

$sql = "SELECT s.rowid, s.nom, c.code as country, se.emtvabe_profile, se.emtvabe_supplier_vat, SUM(f.total_ht) as total, COUNT(DISTINCT f.rowid) as nb"
	. " FROM " . MAIN_DB_PREFIX . "facture_fourn as f INNER JOIN " . MAIN_DB_PREFIX . "societe as s ON s.rowid = f.fk_soc"
	. " LEFT JOIN " . MAIN_DB_PREFIX . "c_country as c ON c.rowid = s.fk_pays LEFT JOIN " . MAIN_DB_PREFIX . "societe_extrafields as se ON se.fk_object = s.rowid"
	. " WHERE f.entity = " . (int) $conf->entity . " AND f.fk_statut IN (1,2) AND f.datef >= '" . $year . "-01-01' AND f.datef <= '" . $year . "-12-31'"
	. ($onlyMissing ? " AND (se.emtvabe_profile IS NULL OR se.emtvabe_profile = '')" : "")
	. " GROUP BY s.rowid, s.nom, c.code, se.emtvabe_profile, se.emtvabe_supplier_vat ORDER BY total DESC";
$resql = $db->query($sql);

llxHeader('', $langs->trans('EmtvabeMenuSuppliers'), '', '', 0, 0, '', '', '', 'mod-emtvabe page-suppliers');
print load_fiche_titre($langs->trans('EmtvabeMenuSuppliers'), '<a href="' . $_SERVER['PHP_SELF'] . '?year=' . ($year - 1) . '&missing=' . $onlyMissing . '">' . img_previous() . '</a> ' . $year . ' <a href="' . $_SERVER['PHP_SELF'] . '?year=' . ($year + 1) . '&missing=' . $onlyMissing . '">' . img_next() . '</a>', 'fa-landmark');
print '<p class="opacitymedium">' . $langs->trans('EmtvabeSuppliersHelp') . '</p>';
print '<form method="GET" action="' . $_SERVER['PHP_SELF'] . '"><input type="hidden" name="year" value="' . $year . '"><label><input type="checkbox" name="missing" value="1"' . ($onlyMissing ? ' checked' : '') . ' onchange="this.form.submit()"> ' . $langs->trans('EmtvabeOnlyWithoutProfile') . '</label></form><br>';

print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '?year=' . $year . '&missing=' . $onlyMissing . '"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Supplier') . '</th><th>' . $langs->trans('Country') . '</th><th class="right">' . $langs->trans('Invoices') . '</th><th class="right">' . $langs->trans('AmountHT') . '</th><th>' . $langs->trans('EmtvabeFieldProfile') . '</th><th>' . $langs->trans('EmtvabeFieldSupplierVat') . '</th></tr>';
$n = 0;
while ($resql && ($o = $db->fetch_object($resql))) {
	$n++;
	print '<tr class="oddeven"><td><input type="hidden" name="soc[]" value="' . (int) $o->rowid . '"><a href="' . DOL_URL_ROOT . '/societe/card.php?socid=' . (int) $o->rowid . '">' . dol_escape_htmltag($o->nom) . '</a></td>';
	print '<td>' . dol_escape_htmltag((string) $o->country) . '</td><td class="right">' . (int) $o->nb . '</td><td class="right amount">' . emtvabe_amount($o->total) . '</td>';
	print '<td>' . emtvabe_select_profile('profile_' . (int) $o->rowid, $profiles, (string) $o->emtvabe_profile, $langs->trans('EmtvabeProfileByLineType')) . '</td><td>';
	if ((string) $o->country !== 'BE') {
		print '<select class="flat" name="vat_' . (int) $o->rowid . '"><option value=""></option>';
		foreach (array('foreign', 'belgian') as $k) {
			print '<option value="' . $k . '"' . ($o->emtvabe_supplier_vat === $k ? ' selected' : '') . '>' . $langs->trans('EmtvabeSupplierVat_' . $k) . '</option>';
		}
		print '</select>';
	}
	print '</td></tr>';
}
if ($n === 0) {
	print '<tr><td colspan="6"><span class="opacitymedium">' . $langs->trans('NoRecordFound') . '</span></td></tr>';
}
print '</table>';
if ($n > 0 && !$canEditSuppliers) {
	print '<div class="opacitymedium center">' . $langs->trans('EmtvabeNeedThirdPartyWrite') . '</div>';
}
if ($n > 0 && $canEditSuppliers) {
	print '<div class="center"><input type="submit" class="button" value="' . $langs->trans('Save') . '"></div>';
}
print '</form>';
print emtvabe_disclaimer();
llxFooter();
$db->close();
