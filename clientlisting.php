<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    clientlisting.php
 * \ingroup emtvabe
 * \brief   Annual listing of Belgian VAT-registered customers, Intervat XML.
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
$year = GETPOSTINT('year') ?: ((int) dol_print_date(dol_now(), '%Y') - 1);
$action = GETPOST('action', 'aZ09');
$svc = new EmtvabeDeclarationService($db);
$settings = EmtvabeDeclarationService::settings();
$yearItems = $svc->yearItems($year);
$lk = EmtvabeListingBuilder::clients($yearItems, $year);
$problems = EmtvabeDeclarationService::setupProblems();
$d = EmtvabeDeclarationService::declarant();
// Franchise: total turnover made in Belgium is mandatory (even 0.00).
$turnover = $settings['regime'] === 'franchise' ? EmtvabeListingBuilder::belgianTurnover($yearItems) : null;

if ($action === 'savexml' && $user->hasRight('emtvabe', 'prepare')) {
	// The download archives the file: token of the session required.
	emtvabe_require_token(false);
	if (empty($problems)) {
		$xml = EmtvabeIntervatXml::clientListing($d, $year, $lk['clients'], array('reference' => 'LK' . $year, 'turnover' => $turnover));
		$errors = EmtvabeXsdValidator::validate($xml, 'LK');
		if (empty($errors)) {
			$name = EmtvabeIntervatXml::fileName('LK', $d['vat'], (string) $year);
			$svc->storeListing('LK', $name, $xml, $user);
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

llxHeader('', $langs->trans('EmtvabeMenuClientListing'), '', '', 0, 0, '', '', '', 'mod-emtvabe page-clientlisting');
$nav = '<a href="' . $_SERVER['PHP_SELF'] . '?year=' . ($year - 1) . '">' . img_previous() . '</a> ' . $year . ' <a href="' . $_SERVER['PHP_SELF'] . '?year=' . ($year + 1) . '">' . img_next() . '</a>';
print load_fiche_titre($langs->trans('EmtvabeClientListingTitle', $year), $nav, 'fa-landmark');
print '<p class="opacitymedium">' . $langs->trans('EmtvabeClientListingHelp', $year + 1) . '</p>';
foreach ($problems as $k) {
	print info_admin($langs->trans($k), 0, 0, 'error');
}
if (!empty($lk['unclassified'])) {
	print info_admin($langs->trans('EmtvabeClientListingUnclassified', $lk['unclassified']), 0, 0, 'warning');
}
if (!empty($lk['missing'])) {
	$l = array();
	foreach ($lk['missing'] as $m) {
		$l[] = '<a href="' . DOL_URL_ROOT . '/societe/card.php?socid=' . (int) $m['socid'] . '">' . dol_escape_htmltag($m['soc']) . '</a> (' . emtvabe_amount($m['turnover']) . ')';
	}
	print info_admin($langs->trans('EmtvabeClientsWithoutNumber') . ' ' . implode(', ', $l), 0, 0, 'warning');
}

print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('ThirdParty') . '</th><th>' . $langs->trans('VATIntra') . '</th><th class="right">' . $langs->trans('EmtvabeTurnover') . '</th><th class="right">' . $langs->trans('AmountVAT') . '</th><th></th></tr>';
foreach ($lk['clients'] as $c) {
	$bad = !EmtvabeVatNumber::isValidBelgian($c['number']);
	print '<tr class="oddeven"><td><a href="' . DOL_URL_ROOT . '/societe/card.php?socid=' . (int) $c['socid'] . '">' . dol_escape_htmltag($c['soc']) . '</a></td><td>BE' . dol_escape_htmltag($c['number']) . ($bad ? ' ' . img_warning($langs->trans('EmtvabeInvalidBelgianNumber')) : '') . '</td>';
	print '<td class="right amount">' . emtvabe_amount($c['turnover']) . '</td><td class="right amount">' . emtvabe_amount($c['vat']) . '</td><td>' . ($c['prior'] ? '<span class="opacitymedium">' . $langs->trans('EmtvabePriorYearCreditNote') . '</span>' : '') . '</td></tr>';
}
if (empty($lk['clients'])) {
	print '<tr><td colspan="5"><span class="opacitymedium">' . $langs->trans('EmtvabeClientListingNothing') . '</span></td></tr>';
} else {
	print '<tr class="liste_total"><td colspan="2">' . $langs->trans('Total') . ' (' . count($lk['clients']) . ')</td><td class="right">' . emtvabe_amount($lk['turnover']) . '</td><td class="right">' . emtvabe_amount($lk['vat']) . '</td><td></td></tr>';
}
print '</table>';
if ($turnover !== null) {
	print '<p>' . $langs->trans('EmtvabeFranchiseTurnover') . ' : <strong>' . emtvabe_amount($turnover) . '</strong></p>';
}

print '<div class="tabsAction">';
if ($user->hasRight('emtvabe', 'prepare')) {
	print dolGetButtonAction($langs->trans('EmtvabeDownloadXml'), '', 'default', $_SERVER['PHP_SELF'] . '?year=' . $year . '&action=savexml&token=' . newToken(), '', empty($problems));
}
print '</div>';
print emtvabe_disclaimer();
llxFooter();
$db->close();
