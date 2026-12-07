<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    index.php
 * \ingroup emtvabe
 * \brief   Periods of a year: status, balance, due date.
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

$langs->loadLangs(array('main', 'bills', 'emtvabe@emtvabe'));
if (!$user->hasRight('emtvabe', 'read')) {
	accessforbidden();
}
emtvabe_refuse_external($user);

$settings = EmtvabeDeclarationService::settings();
$year = GETPOSTINT('year') ?: (int) dol_print_date(dol_now(), '%Y');
$type = GETPOST('type', 'aZ09') === 'M' ? 'M' : (GETPOST('type', 'aZ09') === 'Q' ? 'Q' : $settings['periodicity']);
$today = dol_print_date(dol_now(), '%Y-%m-%d');
$svc = new EmtvabeDeclarationService($db);

llxHeader('', $langs->trans('EmtvabeTitle'), '', '', 0, 0, '', '', '', 'mod-emtvabe page-index');

$link = '<a href="' . $_SERVER['PHP_SELF'] . '?year=' . ($year - 1) . '&type=' . $type . '">' . img_previous() . '</a> ' . $year . ' <a href="' . $_SERVER['PHP_SELF'] . '?year=' . ($year + 1) . '&type=' . $type . '">' . img_next() . '</a>';
print load_fiche_titre($langs->trans('EmtvabeTitle'), $link, 'fa-landmark');

foreach (EmtvabeDeclarationService::setupProblems() as $k) {
	print info_admin($langs->trans($k), 0, 0, 'error');
}
if ($settings['regime'] === 'franchise') {
	print info_admin($langs->trans('EmtvabeFranchiseNoReturn'), 0, 0, 'warning');
}

print '<div class="tabsAction" style="text-align:left; margin-bottom: 6px">';
foreach (array('Q' => 'EmtvabeQuarterly', 'M' => 'EmtvabeMonthly') as $t => $l) {
	print '<a class="butAction' . ($t === $type ? ' butActionRefused' : '') . '" href="' . $_SERVER['PHP_SELF'] . '?year=' . $year . '&type=' . $t . '">' . $langs->trans($l) . '</a>';
}
print '</div>';

print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>' . $langs->trans('EmtvabePeriod') . '</th><th>' . $langs->trans('Status') . '</th>';
print '<th class="right">' . $langs->trans('EmtvabeGrid71') . '</th><th class="right">' . $langs->trans('EmtvabeGrid72') . '</th>';
print '<th class="center">' . $langs->trans('EmtvabeAlerts') . '</th><th class="center">' . $langs->trans('EmtvabeDueDate') . '</th><th></th></tr>';

foreach (EmtvabePeriod::ofYear($type, $year) as $p) {
	$rec = $svc->getRecord($p);
	$closed = $rec && (int) $rec->status === EmtvabeDeclarationService::STATUS_CLOSED;
	$started = $p->start() <= $today;
	$g71 = $g72 = '';
	$alerts = '';
	if ($closed || $started) {
		$c = $svc->compute($p);
		$g = $c['result']['grids'];
		$g71 = isset($g['71']) ? emtvabe_amount($g['71']) : '';
		$g72 = isset($g['72']) ? emtvabe_amount($g['72']) : '';
		$nb = count($c['blocking']);
		$alerts = $nb > 0 ? '<span class="badge badge-danger">' . $nb . '</span>' : ($closed ? '' : img_picto($langs->trans('EmtvabeNoBlockingAlert'), 'tick'));
	}
	if ($closed) {
		$status = '<span class="badge badge-status4">' . $langs->trans('EmtvabeStatusClosed') . '</span>';
	} elseif (!$started) {
		$status = '<span class="opacitymedium">' . $langs->trans('EmtvabeStatusFuture') . '</span>';
	} elseif (!$p->isOver($today)) {
		$status = '<span class="badge badge-status1">' . $langs->trans('EmtvabeStatusInProgress') . '</span>';
	} else {
		$status = '<span class="badge badge-status0">' . $langs->trans('EmtvabeStatusToFile') . '</span>';
	}
	$due = $p->dueDate();
	$dueHtml = dol_print_date(dol_stringtotime($due['date']), 'day');
	if (!$closed && $p->isOver($today) && $due['date'] < $today) {
		$dueHtml = '<span class="error">' . $dueHtml . ' ' . img_warning($langs->trans('EmtvabeLate')) . '</span>';
	}
	if (!$due['official']) {
		$dueHtml .= ' ' . img_help(1, $langs->trans('EmtvabeDueDateComputed'));
	}
	print '<tr class="oddeven">';
	print '<td><a href="' . dol_buildpath('/emtvabe/declaration.php', 1) . '?period=' . $p->key() . '">' . dol_escape_htmltag(emtvabe_period_label($p)) . '</a></td>';
	print '<td>' . $status . '</td><td class="right amount">' . $g71 . '</td><td class="right amount">' . $g72 . '</td>';
	print '<td class="center">' . $alerts . '</td><td class="center">' . $dueHtml . '</td>';
	print '<td class="right"><a class="button smallpaddingimp" href="' . dol_buildpath('/emtvabe/declaration.php', 1) . '?period=' . $p->key() . '">' . $langs->trans('EmtvabeOpen') . '</a></td>';
	print '</tr>';
}
print '</table></div>';

print '<br>' . emtvabe_disclaimer();

llxFooter();
$db->close();
