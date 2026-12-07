<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    card.php
 * \ingroup emtvabe
 * \brief   "Belgian VAT" tab of customer and supplier invoices: operation of
 *          each line, grids fed, period, overrides, mentions printed.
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
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/invoice.lib.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/fourn.lib.php';
dol_include_once('/emtvabe/lib/emtvabe.lib.php');
dol_include_once('/emtvabe/class/actions_emtvabe.class.php');

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('main', 'bills', 'companies', 'emtvabe@emtvabe'));
$element = GETPOST('element', 'aZ09') === 'facture_fourn' ? 'facture_fourn' : 'facture';
$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');

if (!$user->hasRight('emtvabe', 'read') || ($element === 'facture' ? !$user->hasRight('facture', 'lire') : !$user->hasRight('fournisseur', 'facture', 'lire'))) {
	accessforbidden();
}

$object = $element === 'facture' ? new Facture($db) : new FactureFournisseur($db);
if ($object->fetch($id) <= 0 || (int) $object->entity !== (int) $conf->entity) {
	accessforbidden();
}
$object->fetch_thirdparty();
if (!is_object($object->thirdparty)) {
	// Third party deleted or not readable: show the invoice anyway
	require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
	$object->thirdparty = new Societe($db);
}
// Same access rules as the invoice card (sales representatives, external users).
if ($element === 'facture') {
	restrictedArea($user, 'facture', $object->id);
} else {
	restrictedArea($user, 'fournisseur', $object->id, 'facture_fourn', 'facture');
}

$svc = new EmtvabeDeclarationService($db);
$settings = EmtvabeDeclarationService::settings();
$direction = $element === 'facture' ? 'sale' : 'purchase';
$period = $object->date ? EmtvabePeriod::containing($settings['periodicity'], dol_print_date($object->date, '%Y-%m-%d')) : null;

// Is the line in a closed return? Then its classification is frozen.
$frozen = array();
$resql = $db->query("SELECT l.fk_source_line, d.ref, d.period_type, d.period_year, d.period_num FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line as l INNER JOIN " . MAIN_DB_PREFIX . "emtvabe_declaration as d ON d.rowid = l.fk_declaration"
	. " WHERE d.entity = " . (int) $conf->entity . " AND d.status = 1 AND l.source_type = '" . $db->escape($element) . "' AND l.fk_source = " . (int) $object->id);
while ($resql && ($o = $db->fetch_object($resql))) {
	$frozen[(int) $o->fk_source_line] = $o;
}
$canEdit = $user->hasRight('emtvabe', 'prepare');

if ($action === 'save' && $canEdit) {
	emtvabe_require_token(true);
	$docTable = $element === 'facture' ? 'facture_extrafields' : 'facture_fourn_extrafields';
	$lineTable = $element === 'facture' ? 'facturedet_extrafields' : 'facture_fourn_det_extrafields';
	$codes = $direction === 'sale' ? EmtvabeClassifier::saleCodes() : EmtvabeClassifier::purchaseCodes();
	$profiles = $svc->profiles(false);
	$ok = true;
	$v = GETPOST('doc_op', 'aZ09');
	$ok = emtvabe_set_extrafield($db, $docTable, $object->id, 'emtvabe_operation', in_array($v, $codes, true) ? $v : '') && $ok;
	if ($element === 'facture') {
		$m = GETPOST('mention', 'aZ09');
		$ok = emtvabe_set_extrafield($db, $docTable, $object->id, 'emtvabe_mention', in_array($m, array('reno6', 'none'), true) ? $m : '') && $ok;
	}
	foreach ($object->lines as $line) {
		$lid = (int) ($line->id ?: $line->rowid);
		$v = GETPOST('op_' . $lid, 'aZ09');
		$ok = emtvabe_set_extrafield($db, $lineTable, $lid, 'emtvabe_operation', in_array($v, $codes, true) ? $v : '') && $ok;
		if ($element === 'facture_fourn') {
			$pr = GETPOST('profile_' . $lid, 'aZ09');
			$ok = emtvabe_set_extrafield($db, $lineTable, $lid, 'emtvabe_profile', isset($profiles[$pr]) ? $pr : '') && $ok;
			$rc = trim(GETPOST('rc_' . $lid, 'alphanohtml'));
			$ok = emtvabe_set_extrafield($db, $lineTable, $lid, 'emtvabe_rc_rate', $rc === '' ? '' : (string) price2num($rc)) && $ok;
		}
	}
	setEventMessages($langs->trans($ok ? 'RecordSaved' : 'Error'), null, $ok ? 'mesgs' : 'errors');
	header('Location: ' . $_SERVER['PHP_SELF'] . '?element=' . $element . '&id=' . $object->id);
	exit;
}

$title = $langs->trans('EmtvabeTab') . ' - ' . $object->ref;
llxHeader('', $title, '', '', 0, 0, '', '', '', 'mod-emtvabe page-card');

if ($element === 'facture') {
	$head = facture_prepare_head($object);
	print dol_get_fiche_head($head, 'emtvabe', $langs->trans('InvoiceCustomer'), -1, 'bill');
	$linkback = '<a href="' . DOL_URL_ROOT . '/compta/facture/list.php?restore_lastsearch_values=1">' . $langs->trans('BackToList') . '</a>';
	dol_banner_tab($object, 'ref', $linkback, 1, 'ref', 'ref', '<div class="refidno">' . ($object->thirdparty->id > 0 ? $object->thirdparty->getNomUrl(1) : '') . '</div>');
} else {
	$head = facturefourn_prepare_head($object);
	print dol_get_fiche_head($head, 'emtvabe', $langs->trans('SupplierInvoice'), -1, 'supplier_invoice');
	$linkback = '<a href="' . DOL_URL_ROOT . '/fourn/facture/list.php?restore_lastsearch_values=1">' . $langs->trans('BackToList') . '</a>';
	dol_banner_tab($object, 'ref', $linkback, 1, 'ref', 'ref', '<div class="refidno">' . ($object->thirdparty->id > 0 ? $object->thirdparty->getNomUrl(1) : '') . '</div>');
}
print '<div class="clearboth"></div>';

// Facts of the invoice (drafts included)
$b = $svc->builder();
$facts = $direction === 'sale' ? $svc->repo->sales('', '', array(), null, $object->id) : $svc->repo->purchases('', '', array(), null, $object->id);
$items = array();
foreach ($facts as $f) {
	$items[$f->lineId] = $b->item($f);
}
$docOp = '';
$mention = '';
$resql = $db->query("SELECT * FROM " . MAIN_DB_PREFIX . ($element === 'facture' ? 'facture' : 'facture_fourn') . "_extrafields WHERE fk_object = " . (int) $object->id);
if ($resql && ($o = $db->fetch_object($resql))) {
	$docOp = (string) ($o->emtvabe_operation ?? '');
	$mention = (string) ($o->emtvabe_mention ?? '');
}
$lineExtra = array();
$resql = $db->query("SELECT e.* FROM " . MAIN_DB_PREFIX . ($element === 'facture' ? 'facturedet' : 'facture_fourn_det') . "_extrafields as e INNER JOIN " . MAIN_DB_PREFIX . ($element === 'facture' ? 'facturedet' : 'facture_fourn_det') . " as d ON d.rowid = e.fk_object WHERE d." . ($element === 'facture' ? 'fk_facture' : 'fk_facture_fourn') . " = " . (int) $object->id);
while ($resql && ($o = $db->fetch_object($resql))) {
	$lineExtra[(int) $o->fk_object] = $o;
}

print '<br><table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">' . $langs->trans('EmtvabePeriod') . '</td><td>';
if ($period) {
	print '<a href="' . dol_buildpath('/emtvabe/declaration.php', 1) . '?period=' . $period->key() . '">' . dol_escape_htmltag(emtvabe_period_label($period)) . '</a>';
	if (!empty($frozen)) {
		$fr = reset($frozen);
		print ' — ' . $langs->trans('EmtvabeFrozenIn', dol_escape_htmltag($fr->ref));
	} elseif ((int) $object->status === 0) {
		print ' <span class="opacitymedium">(' . $langs->trans('EmtvabeDraftNotCounted') . ')</span>';
	}
}
print '</td></tr>';
print '<tr><td>' . $langs->trans('ThirdParty') . '</td><td>' . dol_escape_htmltag((string) $object->thirdparty->country_code) . ' — ' . $langs->trans('VATIntra') . ' : ' . dol_escape_htmltag((string) $object->thirdparty->tva_intra)
	. ((string) $object->thirdparty->country_code === 'BE' && $object->thirdparty->tva_intra !== '' && !EmtvabeVatNumber::isValidBelgian($object->thirdparty->tva_intra) ? ' ' . img_warning($langs->trans('EmtvabeInvalidBelgianNumber')) : '') . '</td></tr>';
if ($element === 'facture') {
	$outputlangs = $langs;
	// Same language as the PDF: the customer's language only when the multilanguage option is on.
	if (getDolGlobalInt('MAIN_MULTILANGS') && !empty($object->thirdparty->default_lang) && $object->thirdparty->default_lang !== $langs->defaultlang) {
		$outputlangs = new Translate('', $conf);
		$outputlangs->setDefaultLang($object->thirdparty->default_lang);
		$outputlangs->loadLangs(array('main', 'emtvabe@emtvabe'));
	}
	$m = ActionsEmtvabe::mentionsOf($db, (int) $object->id, $outputlangs);
	print '<tr><td>' . $langs->trans('EmtvabeMentionsPrinted') . '</td><td>';
	if (empty($m['texts'])) {
		print '<span class="opacitymedium">' . $langs->trans('EmtvabeNoMention') . '</span>';
	} else {
		print '<div class="small">' . nl2br(dol_escape_htmltag(implode("\n", $m['texts']))) . '</div>';
	}
	foreach ($m['warnings'] as $w) {
		print '<br>' . img_warning() . ' ' . $langs->trans($w);
	}
	if (!getDolGlobalInt('EMTVABE_MENTIONS_ON_PDF', 1)) {
		print '<br><span class="opacitymedium">' . $langs->trans('EmtvabeMentionsDisabled') . '</span>';
	}
	print '</td></tr>';
}
print '</table><br>';

$profiles = $svc->profiles();
if (!empty($frozen)) {
	print info_admin($langs->trans('EmtvabeFrozenHelp'), 0, 0, 'warning');
}
print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '?element=' . $element . '&id=' . $object->id . '"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="save">';
print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>' . $langs->trans('Description') . '</th><th class="right">' . $langs->trans('VATRate') . '</th><th class="right">' . $langs->trans('AmountHT') . '</th><th class="right">' . $langs->trans('AmountVAT') . '</th>';
print '<th>' . $langs->trans('EmtvabeOperation') . '</th><th>' . $langs->trans('EmtvabeGrids') . '</th>';
if ($canEdit) {
	print '<th>' . $langs->trans('EmtvabeOverride') . '</th>';
}
print '</tr>';
foreach ($object->lines as $line) {
	$lid = (int) ($line->id ?: $line->rowid);
	$it = $items[$lid] ?? null;
	$desc = $line->product_ref ? $line->product_ref . ' - ' . $line->product_label : dol_trunc(dol_string_nohtmltag((string) ($line->desc ?? $line->description ?? '')), 60);
	print '<tr class="oddeven"><td class="tdoverflowmax300">' . dol_escape_htmltag($desc) . '</td>';
	print '<td class="right">' . vatrate((string) $line->tva_tx) . (!empty($line->vat_src_code) ? ' (' . dol_escape_htmltag($line->vat_src_code) . ')' : '');
	if ($it && !empty($it['category'])) {
		// What the e-invoice should carry, from the operation retained
		$src = $it['fact']->vatexSource !== '' ? ' — ' . $langs->trans('EmtvabeVatexSrc_' . $it['fact']->vatexSource) . ' : ' . $it['fact']->vatex : '';
		print '<br><span class="opacitymedium small" title="' . dol_escape_htmltag($langs->trans('EmtvabeVatexOfOperation') . $src) . '">' . dol_escape_htmltag($it['category'] . ($it['vatex'] !== '' ? ' ' . $it['vatex'] : '')) . '</span>';
	}
	print '</td>';
	print '<td class="right">' . emtvabe_amount($line->total_ht) . '</td><td class="right">' . emtvabe_amount($element === 'facture' ? $line->total_tva : $line->total_tva) . '</td>';
	if ($it) {
		$alerts = '';
		foreach ($it['alerts'] as $a) {
			$alerts .= '<br>' . ($a['level'] === 'block' ? img_error() : img_warning()) . ' ' . $langs->trans($a['key']);
		}
		print '<td>' . ($it['code'] !== '' ? dol_escape_htmltag($langs->trans('EmtvabeOp_' . $it['code'])) : '<span class="error">' . $langs->trans('EmtvabeUnclassified') . '</span>')
			. '<br><span class="opacitymedium small">' . dol_escape_htmltag($langs->trans($it['trace'])) . ($it['profile'] ? ' — ' . dol_escape_htmltag(emtvabe_profile_label($it['profile']['code'], $it['profile'])) : '') . '</span>' . $alerts . '</td>';
		$cell = array();
		foreach ($it['postings'] as $p) {
			$cell[] = '<span class="badge badge-secondary">' . str_pad((string) $p['grid'], 2, '0', STR_PAD_LEFT) . '</span> ' . emtvabe_amount($p['amount']);
		}
		print '<td class="nowraponall">' . implode('<br>', $cell) . '</td>';
	} else {
		print '<td colspan="2"><span class="opacitymedium">' . $langs->trans('EmtvabeLineNotCounted') . '</span></td>';
	}
	if ($canEdit) {
		$ex = $lineExtra[$lid] ?? null;
		print '<td>' . emtvabe_select_operation('op_' . $lid, $direction, $ex ? (string) $ex->emtvabe_operation : '');
		if ($element === 'facture_fourn') {
			print '<br>' . emtvabe_select_profile('profile_' . $lid, $profiles, $ex ? (string) $ex->emtvabe_profile : '', $langs->trans('EmtvabeProfileInherited'));
			print '<br>' . $langs->trans('EmtvabeRcRate') . ' <input type="text" class="flat width50" name="rc_' . $lid . '" value="' . ($ex && $ex->emtvabe_rc_rate !== null ? dol_escape_htmltag(price2num($ex->emtvabe_rc_rate)) : '') . '" placeholder="21"> %';
		}
		print '</td>';
	}
	print '</tr>';
}
print '</table></div>';

if ($canEdit) {
	print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="2">' . $langs->trans('EmtvabeDocumentSettings') . '</th></tr>';
	$inherited = '';
	if ($element === 'facture' && (int) $object->type === 2 && $docOp === '' && !empty($object->fk_facture_source)) {
		$resql = $db->query("SELECT f.ref, e.emtvabe_operation FROM " . MAIN_DB_PREFIX . "facture as f LEFT JOIN " . MAIN_DB_PREFIX . "facture_extrafields as e ON e.fk_object = f.rowid WHERE f.rowid = " . (int) $object->fk_facture_source);
		$src = $resql ? $db->fetch_object($resql) : null;
		if ($src && (string) $src->emtvabe_operation !== '') {
			$inherited = '<br>' . img_picto('', 'info', 'class="pictofixedwidth"') . $langs->trans('EmtvabeDocOperationInherited', dol_escape_htmltag($src->ref), dol_escape_htmltag($langs->transnoentities('EmtvabeOp_' . $src->emtvabe_operation)));
		}
	}
	print '<tr class="oddeven"><td class="titlefield">' . $langs->trans($direction === 'purchase' ? 'EmtvabeDocOperationPurchase' : 'EmtvabeDocOperation') . '</td><td>' . emtvabe_select_operation('doc_op', $direction, $docOp)
		. ' <span class="opacitymedium">' . $langs->trans($direction === 'purchase' ? 'EmtvabeDocOperationHelpPurchase' : 'EmtvabeDocOperationHelp') . '</span>' . $inherited . '</td></tr>';
	if ($element === 'facture') {
		print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeFieldMention') . '</td><td><select name="mention" class="flat"><option value="">' . $langs->trans('EmtvabeAutomatic') . '</option>';
		foreach (array('reno6', 'none') as $k) {
			print '<option value="' . $k . '"' . ($mention === $k ? ' selected' : '') . '>' . $langs->trans('EmtvabeMentionChoice_' . $k) . '</option>';
		}
		print '</select></td></tr>';
	}
	print '</table><div class="center"><input type="submit" class="button" value="' . $langs->trans('Save') . '"></div>';
}
print '</form>';

print dol_get_fiche_end();
print emtvabe_disclaimer();

llxFooter();
$db->close();
