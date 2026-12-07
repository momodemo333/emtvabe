<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    intracom.php
 * \ingroup emtvabe
 * \brief   Intra-community listing (codes L / T / S) of a period, Intervat XML.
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
if (!$user->hasRight('emtvabe', 'read')) {
	accessforbidden();
}
emtvabe_refuse_external($user);
// The listing is a list of customers: only for a user who may see all third parties.
if (!emtvabe_sees_all_thirdparties($user)) {
	accessforbidden($langs->trans('EmtvabeNeedAllThirdParties'));
}
$settings = EmtvabeDeclarationService::settings();
$today = dol_print_date(dol_now(), '%Y-%m-%d');
$period = EmtvabePeriod::fromKey(GETPOST('period', 'alphanohtml'));
if ($period !== null && $period->type !== $settings['periodicity']) {
	$period = EmtvabePeriod::containing($settings['periodicity'], $period->start());
}
if ($period === null) {
	$period = EmtvabePeriod::containing($settings['periodicity'], $today)->previous();
}
$action = GETPOST('action', 'aZ09');
$svc = new EmtvabeDeclarationService($db);
$ico = $svc->intraListing($period);
$problems = EmtvabeDeclarationService::setupProblems();
$d = EmtvabeDeclarationService::declarant();

$canXml = empty($ico['errors']) && empty($problems) && !empty($ico['lines']) && empty($ico['pending']);
if ($action === 'savexml' && $user->hasRight('emtvabe', 'prepare')) {
	// The download archives the file: token of the session required.
	emtvabe_require_token(false);
	if ($canXml) {
		$xml = EmtvabeIntervatXml::intraListing($d, $period, $ico['lines'], 'ICO' . str_replace('-', '', $period->key()));
		$errors = EmtvabeXsdValidator::validate($xml, 'ICO');
		if (empty($errors)) {
			$name = EmtvabeIntervatXml::fileName('ICO', $d['vat'], $period->key());
			$svc->storeListing('ICO', $name, $xml, $user);
			header('Content-Type: application/xml; charset=UTF-8');
			header('Content-Disposition: attachment; filename="' . $name . '"');
			print $xml;
			exit;
		}
		setEventMessages($langs->trans('EmtvabeXmlRefused'), emtvabe_escape_messages($errors), 'errors');
	} else {
		setEventMessages($langs->trans('EmtvabeXmlRefused'), null, 'errors');
	}
}

llxHeader('', $langs->trans('EmtvabeMenuIntra'), '', '', 0, 0, '', '', '', 'mod-emtvabe page-intracom');
$nav = '<a href="' . $_SERVER['PHP_SELF'] . '?period=' . $period->previous()->key() . '">' . img_previous() . '</a> '
	. dol_escape_htmltag(emtvabe_period_label($period)) . ' <a href="' . $_SERVER['PHP_SELF'] . '?period=' . $period->next()->key() . '">' . img_next() . '</a>';
print load_fiche_titre($langs->trans('EmtvabeIntraTitle', emtvabe_period_label($period)), $nav, 'fa-landmark');
print '<p class="opacitymedium">' . $langs->trans('EmtvabeIntraHelp') . '</p>';
foreach ($problems as $k) {
	print info_admin($langs->trans($k), 0, 0, 'error');
}
if (!empty($ico['pending'])) {
	print info_admin($langs->trans('EmtvabeIntraPending', $ico['pending']), 0, 0, 'warning');
}
foreach ($ico['errors'] as $e) {
	print info_admin($langs->trans($e['key']) . ' — ' . emtvabe_doc_link('facture', $e['docid'], $e['doc']) . ' ' . dol_escape_htmltag($e['soc']), 0, 0, 'error');
}

print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('ThirdParty') . '</th><th>' . $langs->trans('VATIntra') . '</th><th class="center">' . $langs->trans('EmtvabeIcoCode') . '</th>';
print '<th class="right">' . $langs->trans('Amount') . '</th><th>' . $langs->trans('EmtvabeCorrectingPeriod') . '</th><th>' . $langs->trans('Documents') . '</th></tr>';
foreach ($ico['lines'] as $l) {
	$docs = array();
	foreach ($l['docs'] as $id => $ref) {
		$docs[] = emtvabe_doc_link('facture', $id, $ref);
	}
	print '<tr class="oddeven"><td>' . dol_escape_htmltag($l['soc']) . '</td><td>' . dol_escape_htmltag($l['country'] . $l['number']) . '</td><td class="center">' . $l['code'] . '</td>';
	print '<td class="right amount">' . emtvabe_amount($l['amount']) . '</td><td>' . ($l['correcting'] ? dol_escape_htmltag(emtvabe_period_label($l['correcting'])) : '') . '</td><td>' . implode(' ', $docs) . '</td></tr>';
}
if (empty($ico['lines'])) {
	print '<tr><td colspan="6"><span class="opacitymedium">' . $langs->trans('EmtvabeIntraNothing') . '</span></td></tr>';
} else {
	print '<tr class="liste_total"><td colspan="3">' . $langs->trans('Total') . ' (' . count($ico['lines']) . ')</td><td class="right">' . emtvabe_amount($ico['total']) . '</td><td colspan="2"></td></tr>';
}
print '</table>';

print '<div class="tabsAction">';
if ($user->hasRight('emtvabe', 'prepare')) {
	print dolGetButtonAction($langs->trans('EmtvabeDownloadXml'), '', 'default', $_SERVER['PHP_SELF'] . '?period=' . $period->key() . '&action=savexml&token=' . newToken(), '', $canXml);
}
print '</div>';
print emtvabe_disclaimer();
llxFooter();
$db->close();
