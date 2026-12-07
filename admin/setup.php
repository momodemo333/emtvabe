<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    admin/setup.php
 * \ingroup emtvabe
 * \brief   Setup: regime and periodicity, options, purchase profiles, texts of
 *          the invoice mentions, database diagnostic.
 */

$res = 0;
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
dol_include_once('/emtvabe/lib/emtvabe.lib.php');
dol_include_once('/emtvabe/class/emtvabemigrations.class.php');
dol_include_once('/emtvabe/class/emtvabementionresolver.class.php');
dol_include_once('/emtvabe/class/emtvabevatexsource.class.php');

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('admin', 'bills', 'emtvabe@emtvabe'));
if (!$user->admin && !$user->hasRight('emtvabe', 'setup')) {
	accessforbidden();
}
$tab = GETPOST('tab', 'aZ09') ?: 'settings';
$action = GETPOST('action', 'aZ09');
$svc = new EmtvabeDeclarationService($db);
$set = function ($name, $value) use ($db, $conf) {
	if ($value === '' || $value === null) {
		return dolibarr_del_const($db, $name, $conf->entity) >= 0;
	}
	return dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $conf->entity) > 0;
};

if (in_array($action, array('save', 'setrepair', 'saveprofiles', 'savementions', 'savevatexmap', 'confirm_fillvatex'), true)) {
	emtvabe_require_token(true);
}
if ($action === 'save') {
	$ok = true;
	$r = GETPOST('EMTVABE_REGIME', 'aZ09');
	$ok = $set('EMTVABE_REGIME', in_array($r, array('normal', 'franchise'), true) ? $r : 'normal') && $ok;
	$p = GETPOST('EMTVABE_PERIODICITY', 'aZ09');
	$ok = $set('EMTVABE_PERIODICITY', $p === 'M' ? 'M' : 'Q') && $ok;
	foreach (array('EMTVABE_ET14000', 'EMTVABE_REGULARIZE_RC', 'EMTVABE_MENTIONS_ON_PDF') as $c) {
		$ok = $set($c, GETPOSTINT($c) ? '1' : '0') && $ok;
	}
	$ok = $set('EMTVABE_DECLARANT_EMAIL', trim(GETPOST('EMTVABE_DECLARANT_EMAIL', 'alphanohtml'))) && $ok;
	$ok = $set('EMTVABE_DECLARANT_PHONE', trim(GETPOST('EMTVABE_DECLARANT_PHONE', 'alphanohtml'))) && $ok;
	setEventMessages($langs->trans($ok ? 'SetupSaved' : 'Error'), null, $ok ? 'mesgs' : 'errors');
	header('Location: ' . $_SERVER['PHP_SELF']);
	exit;
}
if ($action === 'setrepair') {
	$r = EmtvabeMigrations::createHelper($db)->forceRunAll();
	dolibarr_del_const($db, 'EMTVABE_MIGRATION_FAILED', $conf->entity);
	setEventMessages(empty($r['errors']) ? $langs->trans('EmtvabeRepairDone') : $langs->trans('Error'), emtvabe_escape_messages($r['errors']), empty($r['errors']) ? 'mesgs' : 'errors');
	header('Location: ' . $_SERVER['PHP_SELF']);
	exit;
}
if ($action === 'saveprofiles') {
	foreach ($svc->profiles(false) as $code => $p) {
		$grid = GETPOST('grid_' . $code, 'aZ09');
		$grid = in_array($grid, array('81', '82', '83'), true) ? "'" . $grid . "'" : 'NULL';
		if ($code === 'EXCLUDE') {
			$grid = 'NULL';
		}
		$pct = max(0, min(100, (float) price2num(GETPOST('pct_' . $code, 'alphanohtml'))));
		$rc = trim(GETPOST('rc_' . $code, 'alphanohtml'));
		$db->query("UPDATE " . MAIN_DB_PREFIX . "emtvabe_profile SET grid = " . $grid . ", deductible_pct = " . $pct . ", rc_rate = " . ($rc === '' ? 'NULL' : (float) price2num($rc))
			. ", active = " . (GETPOSTINT('active_' . $code) ? 1 : 0) . " WHERE rowid = " . (int) $p['id']);
	}
	setEventMessages($langs->trans('SetupSaved'), null);
	header('Location: ' . $_SERVER['PHP_SELF'] . '?tab=profiles');
	exit;
}
if ($action === 'savementions') {
	foreach (EmtvabeMentionResolver::KEYS as $k) {
		foreach (array('FR', 'NL', 'EN') as $l) {
			$set('EMTVABE_MENTION_' . $k . '_' . $l, trim(GETPOST('m_' . $k . '_' . $l, 'restricthtml')));
		}
	}
	setEventMessages($langs->trans('SetupSaved'), null);
	header('Location: ' . $_SERVER['PHP_SELF'] . '?tab=mentions');
	exit;
}

if ($action === 'savevatexmap') {
	$map = array();
	$codes = GETPOST('vx_code', 'array');
	$values = GETPOST('vx_value', 'array');
	$bad = array();
	$unknown = array();
	foreach ((array) $codes as $i => $c) {
		$c = strtoupper(trim((string) $c));
		$v = EmtvabeVatexResolver::clean(isset($values[$i]) ? $values[$i] : '');
		if ($c === '' || $v === '') {
			continue;
		}
		if (!preg_match('/^[A-Z0-9_+.-]{1,10}$/', $c) || !EmtvabeVatexResolver::isValidCode($v)) {
			$bad[] = $c . ' = ' . $v;
			continue;
		}
		$map[$c] = $v;
		if (!EmtvabeVatexResolver::isKnownCode($v)) {
			$unknown[] = $c . ' = ' . $v;
		}
	}
	$ok = EmtvabeVatexSource::saveModuleMap($db, $map);
	if (!empty($unknown)) {
		setEventMessages($langs->trans('EmtvabeVatexUnknown'), emtvabe_escape_messages($unknown), 'warnings');
	}
	if (!empty($bad)) {
		setEventMessages($langs->trans('EmtvabeVatexInvalid'), emtvabe_escape_messages($bad), 'warnings');
	}
	setEventMessages($langs->trans($ok ? 'SetupSaved' : 'Error'), null, $ok ? 'mesgs' : 'errors');
	header('Location: ' . $_SERVER['PHP_SELF'] . '?tab=vatex');
	exit;
}
if ($action === 'confirm_fillvatex' && $user->admin && EmtvabeVatexSource::hasCoreColumn($db)) {
	$n = EmtvabeVatexSource::fillCoreColumn($db, array_map('intval', (array) GETPOST('fill', 'array')));
	if ($n >= 0) {
		setEventMessages($langs->trans('EmtvabeVatexFilled', $n), null);
	} else {
		setEventMessages($langs->trans('Error'), null, 'errors');
	}
	header('Location: ' . $_SERVER['PHP_SELF'] . '?tab=vatex');
	exit;
}

llxHeader('', $langs->trans('EmtvabeSetup'), '', '', 0, 0, '', '', '', 'mod-emtvabe page-admin');
$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">' . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre($langs->trans('EmtvabeSetup'), $linkback, 'title_setup');
print dol_get_fiche_head(emtvabe_admin_prepare_head(), $tab, '', -1, 'fa-landmark');
print info_admin($langs->trans('EmtvabeDisclaimer'), 0, 0, 'warning');

if ($tab === 'settings') {
	$s = EmtvabeDeclarationService::settings();
	foreach (EmtvabeDeclarationService::setupProblems() as $k) {
		print info_admin($langs->trans($k), 0, 0, 'error');
	}
	print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="save">';
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Parameter') . '</th><th>' . $langs->trans('Value') . '</th></tr>';
	$d = EmtvabeDeclarationService::declarant();
	print '<tr class="oddeven"><td class="titlefieldmiddle">' . $langs->trans('EmtvabeDeclarantVat') . '</td><td>' . dol_escape_htmltag($d['vat']) . ' ' . (EmtvabeVatNumber::isValidBelgian($d['vat']) ? img_picto('', 'tick') : img_error($langs->trans('EmtvabeSetupInvalidVatNumber'))) . ' <a href="' . DOL_URL_ROOT . '/admin/company.php">' . img_edit() . '</a></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeRegime') . '</td><td><select name="EMTVABE_REGIME" class="flat">';
	foreach (array('normal', 'franchise') as $v) {
		print '<option value="' . $v . '"' . ($s['regime'] === $v ? ' selected' : '') . '>' . $langs->trans('EmtvabeRegime_' . $v) . '</option>';
	}
	print '</select><br><span class="opacitymedium">' . $langs->trans('EmtvabeRegimeHelp') . '</span></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabePeriodicity') . '</td><td><select name="EMTVABE_PERIODICITY" class="flat">';
	foreach (array('Q' => 'EmtvabeQuarterly', 'M' => 'EmtvabeMonthly') as $v => $l) {
		print '<option value="' . $v . '"' . ($s['periodicity'] === $v ? ' selected' : '') . '>' . $langs->trans($l) . '</option>';
	}
	print '</select></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeET14000') . '</td><td><input type="checkbox" name="EMTVABE_ET14000" value="1"' . ($s['et14000'] ? ' checked' : '') . '> <span class="opacitymedium">' . $langs->trans('EmtvabeET14000Help') . '</span></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeRegularizeRc') . '</td><td><input type="checkbox" name="EMTVABE_REGULARIZE_RC" value="1"' . ($s['regularize_rc'] ? ' checked' : '') . '> <span class="opacitymedium">' . $langs->trans('EmtvabeRegularizeRcHelp') . '</span></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeMentionsOnPdf') . '</td><td><input type="checkbox" name="EMTVABE_MENTIONS_ON_PDF" value="1"' . (getDolGlobalInt('EMTVABE_MENTIONS_ON_PDF', 1) ? ' checked' : '') . '></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeDeclarantEmail') . '</td><td><input type="text" class="flat minwidth300" name="EMTVABE_DECLARANT_EMAIL" value="' . dol_escape_htmltag(getDolGlobalString('EMTVABE_DECLARANT_EMAIL')) . '" placeholder="' . dol_escape_htmltag((string) $mysoc->email) . '"></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeDeclarantPhone') . '</td><td><input type="text" class="flat minwidth200" name="EMTVABE_DECLARANT_PHONE" value="' . dol_escape_htmltag(getDolGlobalString('EMTVABE_DECLARANT_PHONE')) . '" placeholder="' . dol_escape_htmltag((string) $mysoc->phone) . '"></td></tr>';
	print '</table><div class="center"><input type="submit" class="button" value="' . $langs->trans('Save') . '"></div></form><br>';

	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('EmtvabeOutOfScope') . '</th></tr><tr class="oddeven"><td>' . $langs->trans('EmtvabeOutOfScopeText') . '</td></tr></table><br>';

	$schema = (new EmtvabeMigrationHelper($db, 'emtvabe', EmtvabeMigrations::MODULE_VERSION))->verifySchema(EmtvabeMigrations::getExpectedSchema());
	print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="2">' . $langs->trans('EmtvabeDiagnostic') . '</th></tr>';
	print '<tr class="oddeven"><td class="titlefieldmiddle">' . $langs->trans('EmtvabeDbVersion') . '</td><td>' . dol_escape_htmltag(getDolGlobalString('EMTVABE_DB_VERSION', '-')) . ' / ' . EmtvabeMigrations::MODULE_VERSION . '</td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeSchema') . '</td><td>' . ($schema['ok'] ? img_picto('', 'tick') . ' OK' : img_error() . ' ' . dol_escape_htmltag(json_encode(array('tables' => $schema['missing_tables'], 'columns' => $schema['missing_columns'])))) . '</td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeXsd') . '</td><td>' . dol_escape_htmltag(implode(', ', EmtvabeXsdValidator::SCHEMAS)) . ' — ' . (class_exists('DOMDocument') ? img_picto('', 'tick') . ' dom' : img_error() . ' dom') . '</td></tr>';
	print '</table><form method="POST" action="' . $_SERVER['PHP_SELF'] . '" class="center"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="setrepair">';
	print '<input type="submit" class="button" value="' . dol_escape_htmltag($langs->trans('EmtvabeRepair')) . '"></form>';
}

if ($tab === 'settings') {
	$changed = $svc->scopeChangeDocuments();
	if (!empty($changed)) {
		print '<br>' . load_fiche_titre($langs->trans('EmtvabeScopeChangeTitle'), '', '');
		print info_admin($langs->trans('EmtvabeScopeChangeHelp'), 0, 0, 'warning');
		print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Ref') . '</th><th>' . $langs->trans('EmtvabeDocOperation') . '</th></tr>';
		foreach ($changed as $c) {
			print '<tr class="oddeven"><td>' . emtvabe_doc_link($c['type'], $c['id'], $c['ref']) . '</td><td>' . dol_escape_htmltag($langs->trans('EmtvabeOp_' . $c['op'])) . '</td></tr>';
		}
		print '</table>';
	}
}

if ($tab === 'profiles') {
	print '<p class="opacitymedium">' . $langs->trans('EmtvabeProfilesHelp') . '</p>';
	print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '?tab=profiles"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="saveprofiles">';
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Code') . '</th><th>' . $langs->trans('Label') . '</th><th>' . $langs->trans('EmtvabeGrid') . '</th><th>' . $langs->trans('EmtvabeDeductiblePct') . '</th><th>' . $langs->trans('EmtvabeRcRate') . '</th><th class="center">' . $langs->trans('Active') . '</th></tr>';
	foreach ($svc->profiles(false) as $code => $p) {
		print '<tr class="oddeven"><td>' . dol_escape_htmltag($code) . '</td><td>' . dol_escape_htmltag($langs->trans('EmtvabeProfile_' . $code)) . '</td><td>';
		if ($code === 'EXCLUDE') {
			print '<span class="opacitymedium">' . $langs->trans('EmtvabeNotDeclared') . '</span>';
		} else {
			print '<select class="flat" name="grid_' . $code . '">';
			foreach (array('81', '82', '83') as $g) {
				print '<option value="' . $g . '"' . ($p['grid'] === $g ? ' selected' : '') . '>' . $g . ' — ' . dol_escape_htmltag(emtvabe_grid_label($g)) . '</option>';
			}
			print '</select>';
		}
		print '</td><td><input type="text" class="flat width50" name="pct_' . $code . '" value="' . price2num($p['pct']) . '"> %</td>';
		print '<td><input type="text" class="flat width50" name="rc_' . $code . '" value="' . ($p['rc_rate'] === null ? '' : price2num($p['rc_rate'])) . '" placeholder="21"> %</td>';
		print '<td class="center"><input type="checkbox" name="active_' . $code . '" value="1"' . ($p['active'] ? ' checked' : '') . '></td></tr>';
	}
	print '</table><div class="center"><input type="submit" class="button" value="' . $langs->trans('Save') . '"></div></form>';
}

if ($tab === 'mentions') {
	print '<p class="opacitymedium">' . $langs->trans('EmtvabeMentionsHelp') . '</p>';
	print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '?tab=mentions"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="savementions">';
	$defaults = array();
	foreach (array('fr_BE' => 'FR', 'nl_BE' => 'NL', 'en_US' => 'EN') as $code => $l) {
		$tl = new Translate('', $conf);
		$tl->setDefaultLang($code);
		$tl->loadLangs(array('main', 'emtvabe@emtvabe'));
		$defaults[$l] = $tl;
	}
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('EmtvabeMention') . '</th><th>FR</th><th>NL</th><th>EN</th></tr>';
	foreach (EmtvabeMentionResolver::KEYS as $k) {
		print '<tr class="oddeven"><td class="titlefieldmiddle">' . $langs->trans('EmtvabeMentionCase_' . $k) . '</td>';
		foreach (array('FR', 'NL', 'EN') as $l) {
			print '<td><textarea class="flat centpercent" rows="3" name="m_' . $k . '_' . $l . '" placeholder="' . dol_escape_htmltag($defaults[$l]->transnoentities('EmtvabeMention_' . $k)) . '">' . dol_escape_htmltag(getDolGlobalString('EMTVABE_MENTION_' . $k . '_' . $l)) . '</textarea></td>';
		}
		print '</tr>';
	}
	print '</table><div class="center"><input type="submit" class="button" value="' . $langs->trans('Save') . '"></div></form>';
}

if ($tab === 'vatex') {
	$core = EmtvabeVatexSource::hasCoreColumn($db);
	$peppol = EmtvabeVatexSource::hasEmpeppolTable($db);
	$company = getDolGlobalString('MAIN_INFO_SOCIETE_VAT_EXEMPTION_CODE');
	$map = EmtvabeVatexSource::moduleMap();
	$resolver = EmtvabeVatexSource::resolver($db);
	$rows = EmtvabeVatexSource::rows($db);
	$yes = function ($b) {
		return $b ? img_picto('', 'tick') : img_picto('', 'cross');
	};
	print '<p class="opacitymedium">' . $langs->trans('EmtvabeVatexHelp') . '</p>';
	print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="2">' . $langs->trans('EmtvabeVatexSources') . '</th></tr>';
	print '<tr class="oddeven"><td class="titlefieldmiddle">1. ' . $langs->trans('EmtvabeVatexSrc_core') . '</td><td>' . $yes($core) . ' ' . $langs->trans($core ? 'EmtvabeVatexCoreYes' : 'EmtvabeVatexCoreNo') . '</td></tr>';
	print '<tr class="oddeven"><td>2. ' . $langs->trans('EmtvabeVatexSrc_company') . '</td><td>' . ($company !== '' ? '<code>' . dol_escape_htmltag($company) . '</code>' : '<span class="opacitymedium">' . $langs->trans('None') . '</span>')
		. ' — ' . $langs->trans(getDolGlobalString('EMTVABE_REGIME', 'normal') === 'franchise' ? 'EmtvabeVatexCompanyUsed' : 'EmtvabeVatexCompanyUnused') . '</td></tr>';
	print '<tr class="oddeven"><td>3. ' . $langs->trans('EmtvabeVatexSrc_empeppol') . '</td><td>' . $yes($peppol) . '</td></tr>';
	print '<tr class="oddeven"><td>4. ' . $langs->trans('EmtvabeVatexSrc_module') . '</td><td>' . count($map) . '</td></tr>';
	print '</table><br>';

	// Rates at 0 % of the dictionary and the code each one resolves to
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Code') . '</th><th class="right">' . $langs->trans('Rate') . '</th><th class="center">' . $langs->trans('Active') . '</th>';
	if ($core) {
		print '<th>einvoice_vatex</th>';
	}
	if ($peppol) {
		print '<th>emPeppol</th>';
	}
	print '<th>' . $langs->trans('EmtvabeVatexSrc_module') . '</th><th>' . $langs->trans('EmtvabeVatexResolved') . '</th><th>' . $langs->trans('EmtvabeVatexCategory') . '</th><th>' . $langs->trans('EmtvabeVatexSource') . '</th></tr>';
	foreach ($rows as $r) {
		if ($r['rate'] > 0 && (string) $r['core'] === '' && $r['empeppol'] === '') {
			continue;
		}
		$x = $resolver->resolve($r['rate'], $r['code']);
		print '<tr class="oddeven"><td>' . ($r['code'] !== '' ? dol_escape_htmltag($r['code']) : '<span class="opacitymedium">—</span>') . '</td><td class="right">' . vatrate((string) $r['rate']) . '</td><td class="center">' . $yes($r['active']) . '</td>';
		if ($core) {
			print '<td>' . dol_escape_htmltag((string) $r['core']) . '</td>';
		}
		if ($peppol) {
			print '<td>' . dol_escape_htmltag($r['empeppol']) . '</td>';
		}
		$m = strtoupper($r['code']);
		$warn = array();
		if ($r['rate'] > 0) {
			$warn[] = $langs->trans('EmtvabeVatexOnTaxedRate');
		}
		foreach (array((string) $r['core'], $r['empeppol'], isset($map[$m]) ? $map[$m] : '') as $v) {
			if ($v !== '' && !EmtvabeVatexResolver::isKnownCode($v)) {
				$warn[] = $langs->trans('EmtvabeVatexUnknown') . ' ' . $v;
			}
		}
		print '<td>' . (isset($map[$m]) ? dol_escape_htmltag($map[$m]) : '') . '</td><td><code>' . dol_escape_htmltag($x['vatex']) . '</code></td><td>' . dol_escape_htmltag($x['category']) . '</td>';
		print '<td>' . ($x['source'] !== '' ? $langs->trans('EmtvabeVatexSrc_' . $x['source']) : '');
		foreach (array_unique($warn) as $w) {
			print '<br>' . img_warning() . ' ' . dol_escape_htmltag($w);
		}
		print '</td></tr>';
	}
	print '</table><br>';

	// Correspondence of emtvabe
	print load_fiche_titre($langs->trans('EmtvabeVatexMapTitle'), '', '');
	print '<p class="opacitymedium">' . $langs->trans($core ? 'EmtvabeVatexMapHelpCore' : 'EmtvabeVatexMapHelp') . '</p>';
	print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '?tab=vatex"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="savevatexmap">';
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('EmtvabeVatexVatCode') . '</th><th>' . $langs->trans('EmtvabeVatexCode') . '</th></tr>';
	$codes = array_keys($map);
	foreach ($rows as $r) {
		if ($r['rate'] <= 0 && $r['code'] !== '' && !in_array(strtoupper($r['code']), $codes, true)) {
			$codes[] = strtoupper($r['code']);
		}
	}
	$codes[] = '';
	foreach ($codes as $i => $c) {
		print '<tr class="oddeven"><td><input type="text" class="flat width100" maxlength="10" name="vx_code[' . $i . ']" value="' . dol_escape_htmltag($c) . '"></td>';
		print '<td><input type="text" class="flat minwidth200" maxlength="32" name="vx_value[' . $i . ']" value="' . dol_escape_htmltag(isset($map[$c]) ? $map[$c] : '') . '" placeholder="VATEX-EU-…"></td></tr>';
	}
	print '</table><div class="center"><input type="submit" class="button" value="' . $langs->trans('Save') . '"></div></form>';

	// Dolibarr 24+: fill the core column, never overwriting a value
	if ($core && $user->admin) {
		$preview = EmtvabeVatexSource::fillPreview($db);
		print '<br>' . load_fiche_titre($langs->trans('EmtvabeVatexFillTitle'), '', '');
		print '<p class="opacitymedium">' . $langs->trans('EmtvabeVatexFillHelp') . '</p>';
		if (empty($preview['fill'])) {
			print '<p>' . $langs->trans('EmtvabeVatexFillNothing') . '</p>';
		} else {
			print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '?tab=vatex"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="confirm_fillvatex">';
			print '<table class="noborder centpercent"><tr class="liste_titre"><th class="center">' . $langs->trans('Select') . '</th><th>' . $langs->trans('Code') . '</th><th>einvoice_vatex</th><th>' . $langs->trans('EmtvabeVatexSource') . '</th></tr>';
			foreach ($preview['fill'] as $p) {
				print '<tr class="oddeven"><td class="center"><input type="checkbox" name="fill[]" value="' . (int) $p['rowid'] . '" checked></td><td>' . dol_escape_htmltag($p['code']) . '</td><td><span class="opacitymedium">' . $langs->trans('EmtvabeVatexEmpty') . '</span> → <code>' . dol_escape_htmltag($p['vatex']) . '</code></td><td>' . $langs->trans('EmtvabeVatexSrc_' . $p['source']) . '</td></tr>';
			}
			print '</table><div class="center"><input type="submit" class="button" value="' . dol_escape_htmltag($langs->trans('EmtvabeVatexFillButton')) . '"></div></form>';
		}
		if (!empty($preview['conflicts'])) {
			print '<div class="warning">' . $langs->trans('EmtvabeVatexConflicts') . '<ul>';
			foreach ($preview['conflicts'] as $c) {
				print '<li>' . dol_escape_htmltag($c['code']) . ' : <code>' . dol_escape_htmltag($c['core']) . '</code> (' . $langs->trans('EmtvabeVatexProposed') . ' <code>' . dol_escape_htmltag($c['proposed']) . '</code>)</li>';
			}
			print '</ul></div>';
		}
	}
}

print dol_get_fiche_end();
llxFooter();
$db->close();
