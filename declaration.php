<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    declaration.php
 * \ingroup emtvabe
 * \brief   Periodic VAT return of one period: grids, detail, alerts,
 *          adjustments, files (Intervat XML, CSV, PDF), journal, closing.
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
require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';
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

$settings = EmtvabeDeclarationService::settings();
$today = dol_print_date(dol_now(), '%Y-%m-%d');
$period = EmtvabePeriod::fromKey(GETPOST('period', 'alphanohtml'));
if ($period === null) {
	$period = EmtvabePeriod::containing($settings['periodicity'], $today)->previous();
}
$tab = GETPOST('tab', 'aZ09') ?: 'grids';
$action = GETPOST('action', 'aZ09');
$gridFilter = GETPOST('grid', 'aZ09');
emtvabe_refuse_external($user);
// Names and VAT numbers of third parties are only shown to a user who may see
// all third parties; amounts and grids are the return of the company.
$seeAll = emtvabe_sees_all_thirdparties($user);
$canPrepare = $user->hasRight('emtvabe', 'prepare');
$canClose = $user->hasRight('emtvabe', 'close');
$svc = new EmtvabeDeclarationService($db);
$form = new Form($db);
$self = $_SERVER['PHP_SELF'] . '?period=' . urlencode($period->key());

// ---------------------------------------------------------------------------
// Actions
// ---------------------------------------------------------------------------
// Every action that writes carries the token of the session, checked here
// whatever the CSRF level of the instance. Forms are POST; the confirmation
// dialogs of Dolibarr and the XML download (which archives the file) come
// back as GET with the token.
if (in_array($action, array('addadjust', 'setapplychanges', 'saveoptions'), true)) {
	emtvabe_require_token(true);
} elseif (in_array($action, array('confirm_deladjust', 'confirm_close', 'confirm_reopen', 'savexml'), true)) {
	emtvabe_require_token(false);
}
if ($action === 'addadjust' && $canPrepare) {
	$amount = price2num(GETPOST('amount', 'alphanohtml'), 'MT');
	if ($svc->addAdjustment($period, GETPOST('adjgrid', 'aZ09'), (float) $amount, GETPOST('label', 'alphanohtml'), $user) > 0) {
		setEventMessages($langs->trans('EmtvabeAdjustmentAdded'), null);
		header('Location: ' . $self . '&tab=adjust');
		exit;
	}
	setEventMessages(emtvabe_error_text($svc->error), null, 'errors');
	$tab = 'adjust';
}
if ($action === 'confirm_deladjust' && $canPrepare && GETPOST('confirm', 'alpha') === 'yes') {
	$svc->deleteAdjustment($period, GETPOSTINT('adjid'), $user);
	header('Location: ' . $self . '&tab=adjust');
	exit;
}
if ($action === 'setapplychanges' && $canPrepare) {
	$n = $svc->applyChanges($period, $user);
	if ($n < 0) {
		setEventMessages(emtvabe_error_text($svc->error), null, 'errors');
	} else {
		setEventMessages($langs->trans('EmtvabeChangesApplied', $n), null);
	}
	header('Location: ' . $self . '&tab=alerts');
	exit;
}
if ($action === 'saveoptions' && $canPrepare) {
	$rec = $svc->getRecord($period);
	if ($rec && (int) $rec->status === EmtvabeDeclarationService::STATUS_CLOSED) {
		$svc->saveOptions($period, array('intervat_ref' => trim(GETPOST('intervat_ref', 'alphanohtml'))), $user);
	} else {
		$svc->saveOptions($period, array(
			'ask_restitution' => GETPOSTINT('ask_restitution'),
			'client_listing_nihil' => GETPOSTINT('client_listing_nihil'),
			'intervat_ref' => trim(GETPOST('intervat_ref', 'alphanohtml')),
		), $user);
	}
	setEventMessages($langs->trans('SetupSaved'), null);
	header('Location: ' . $self . '&tab=files');
	exit;
}
if ($action === 'confirm_close' && $canClose && GETPOST('confirm', 'alpha') === 'yes') {
	if ($svc->close($period, $user, trim(GETPOST('intervat_ref', 'alphanohtml'))) > 0) {
		setEventMessages($langs->trans('EmtvabePeriodClosed'), null);
	} else {
		setEventMessages(emtvabe_error_text($svc->error), null, 'errors');
	}
	header('Location: ' . $self);
	exit;
}
if ($action === 'confirm_reopen' && $canClose && GETPOST('confirm', 'alpha') === 'yes') {
	if ($svc->reopen($period, $user, GETPOST('reason', 'alphanohtml')) > 0) {
		setEventMessages($langs->trans('EmtvabePeriodReopened'), null);
		$recR = $svc->getRecord($period);
		if ($recR && $recR->date_due && substr((string) $recR->date_due, 0, 10) < dol_print_date(dol_now(), '%Y-%m-%d')) {
			setEventMessages($langs->trans('EmtvabeWarnReopenedAfterDue'), null, 'warnings');
		}
	} else {
		setEventMessages(emtvabe_error_text($svc->error), null, 'errors');
	}
	header('Location: ' . $self);
	exit;
}
if ($action === 'savexml' && $canPrepare) {
	$r = $svc->vatReturnXml($period, $user);
	if (empty($r['errors'])) {
		header('Content-Type: application/xml; charset=UTF-8');
		header('Content-Disposition: attachment; filename="' . $r['filename'] . '"');
		header('Content-Length: ' . strlen($r['xml']));
		print $r['xml'];
		exit;
	}
	setEventMessages($langs->trans('EmtvabeXmlRefused'), array_map('emtvabe_error_text', $r['errors']), 'errors');
	$tab = 'files';
}
if ($action === 'csv' || $action === 'pdf') {
	$c = $svc->compute($period);
	$rows = array();
	if (!empty($c['closed'])) {
		foreach ($c['snapshot'] as $s) {
			$rows[] = array('type' => $s->source_type, 'ref' => $s->doc_ref, 'date' => substr((string) $s->doc_date, 0, 10), 'soc' => (string) $s->socname, 'vat' => '',
				'line' => (int) $s->fk_source_line, 'code' => (string) $s->operation_code, 'rate' => '', 'ht' => '', 'tva' => '', 'grid' => (string) $s->grid, 'amount' => (float) $s->amount, 'late' => (int) $s->late);
		}
	} else {
		foreach ($c['items'] as $it) {
			$f = $it['fact'];
			$postings = $it['postings'] ?: array(array('grid' => '', 'amount' => 0));
			foreach ($postings as $p) {
				$rows[] = array('type' => $f->sourceType, 'ref' => $f->docRef, 'date' => $f->docDate, 'soc' => $f->socName, 'vat' => $f->vatNumber, 'line' => $f->lineId,
					'code' => $it['code'], 'rate' => $f->rate, 'ht' => $f->totalHt, 'tva' => $f->totalVat, 'grid' => $p['grid'], 'amount' => $p['amount'], 'late' => $f->late ? 1 : 0);
			}
		}
	}
	if (!$seeAll) {
		foreach ($rows as $k => $r) {
			$rows[$k]['soc'] = '';
			$rows[$k]['vat'] = '';
		}
	}
	$d = EmtvabeDeclarationService::declarant();
	if ($action === 'csv') {
		$name = 'TVA_BE' . EmtvabeVatNumber::belgianDigits($d['vat']) . '_' . str_replace('-', '', $period->key()) . '_detail.csv';
		header('Content-Type: text/csv; charset=UTF-8');
		header('Content-Disposition: attachment; filename="' . $name . '"');
		$out = fopen('php://output', 'w');
		// Text that a spreadsheet would read as a formula is prefixed with a quote.
		$cell = 'emtvabe_csv_cell';
		fwrite($out, "\xEF\xBB\xBF");
		fputcsv($out, array('section', 'grid', 'amount'), ';');
		foreach ($c['result']['grids'] as $g => $v) {
			fputcsv($out, array('grid', str_pad((string) $g, 2, '0', STR_PAD_LEFT), number_format((float) $v, 2, '.', '')), ';');
		}
		foreach ($c['adjustments'] as $a) {
			fputcsv($out, array('adjustment', $a->grid, number_format((float) $a->amount, 2, '.', ''), $cell($a->label)), ';');
		}
		fputcsv($out, array(), ';');
		fputcsv($out, array('document_type', 'document', 'date', 'thirdparty', 'vat_number', 'line_id', 'operation', 'rate', 'line_excl_vat', 'line_vat', 'grid', 'amount', 'late'), ';');
		foreach ($rows as $r) {
			fputcsv($out, array($r['type'], $cell($r['ref']), $r['date'], $cell($r['soc']), $cell($r['vat']), $r['line'], $r['code'], $r['rate'], $r['ht'] === '' ? '' : number_format((float) $r['ht'], 2, '.', ''),
				$r['tva'] === '' ? '' : number_format((float) $r['tva'], 2, '.', ''), $r['grid'], number_format((float) $r['amount'], 2, '.', ''), $r['late']), ';');
		}
		fclose($out);
		exit;
	}
	dol_include_once('/emtvabe/class/emtvabepdfsummary.class.php');
	$pdf = EmtvabePdfSummary::build($period, $c, $rows, $d, $langs);
	$name = 'TVA_BE' . EmtvabeVatNumber::belgianDigits($d['vat']) . '_' . str_replace('-', '', $period->key()) . '.pdf';
	header('Content-Type: application/pdf');
	header('Content-Disposition: attachment; filename="' . $name . '"');
	print $pdf;
	exit;
}

// ---------------------------------------------------------------------------
// View
// ---------------------------------------------------------------------------
$c = $svc->compute($period);
$rec = $c['record'];
$closed = !empty($c['closed']);
$grids = $c['result']['grids'];

llxHeader('', $langs->trans('EmtvabeReturnOf', emtvabe_period_label($period)), '', '', 0, 0, '', '', '', 'mod-emtvabe page-declaration');
if (!$seeAll) {
	print info_admin($langs->trans('EmtvabeThirdPartiesHidden'), 0, 0, 'info');
}

if ($action === 'close') {
	$formq = array(array('type' => 'text', 'name' => 'intervat_ref', 'label' => $langs->trans('EmtvabeIntervatRef'), 'value' => $rec ? (string) $rec->intervat_ref : '', 'morecss' => 'minwidth200'));
	print $form->formconfirm($self, $langs->trans('EmtvabeClosePeriod'), $langs->trans('EmtvabeConfirmClose', emtvabe_period_label($period)), 'confirm_close', $formq, 'yes', 1, 230, 600);
}
if ($action === 'deladjust') {
	print $form->formconfirm($self . '&tab=adjust&adjid=' . GETPOSTINT('adjid'), $langs->trans('Delete'), $langs->trans('EmtvabeConfirmDeleteAdjustment'), 'confirm_deladjust', '', 'no', 1);
}
if ($action === 'reopen') {
	$formq = array(array('type' => 'text', 'name' => 'reason', 'label' => $langs->trans('EmtvabeReason'), 'value' => '', 'morecss' => 'minwidth300'));
	print $form->formconfirm($self, $langs->trans('EmtvabeReopenPeriod'), $langs->trans('EmtvabeConfirmReopen'), 'confirm_reopen', $formq, 'no', 1, 230, 600);
}

$prev = $period->previous();
$next = $period->next();
$nav = '<a href="' . $_SERVER['PHP_SELF'] . '?period=' . $prev->key() . '&tab=' . $tab . '">' . img_previous() . '</a> '
	. '<a href="' . $_SERVER['PHP_SELF'] . '?period=' . $next->key() . '&tab=' . $tab . '">' . img_next() . '</a>';
print load_fiche_titre($langs->trans('EmtvabeReturnOf', emtvabe_period_label($period)), $nav, 'fa-landmark');

print dol_get_fiche_head(emtvabe_declaration_head($period, $tab), $tab, '', -1);

// Summary
$due = $period->dueDate();
print '<div class="fichecenter"><table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">' . $langs->trans('EmtvabePeriod') . '</td><td>' . dol_escape_htmltag(emtvabe_period_label($period)) . ' (' . dol_print_date(dol_stringtotime($period->start()), 'day') . ' – ' . dol_print_date(dol_stringtotime($period->end()), 'day') . ')</td></tr>';
print '<tr><td>' . $langs->trans('Status') . '</td><td>' . ($closed ? '<span class="badge badge-status4">' . $langs->trans('EmtvabeStatusClosed') . '</span> ' . dol_print_date($db->jdate($rec->date_closed), 'dayhour') : '<span class="badge badge-status1">' . $langs->trans('EmtvabeStatusOpen') . '</span>') . '</td></tr>';
print '<tr><td>' . $langs->trans('EmtvabeDueDate') . '</td><td>' . dol_print_date(dol_stringtotime($due['date']), 'day') . ($due['official'] ? '' : ' <span class="opacitymedium">(' . $langs->trans('EmtvabeDueDateComputed') . ')</span>') . '</td></tr>';
$balance = isset($grids['72']) ? '<span class="amount">' . emtvabe_amount($grids['72']) . '</span> — ' . $langs->trans('EmtvabeGrid72') : '<span class="amount">' . emtvabe_amount($grids['71'] ?? 0) . '</span> — ' . $langs->trans('EmtvabeGrid71');
print '<tr><td>' . $langs->trans('EmtvabeBalance') . '</td><td><strong>' . $balance . '</strong></td></tr>';
if ($rec && $rec->intervat_ref) {
	print '<tr><td>' . $langs->trans('EmtvabeIntervatRef') . '</td><td>' . dol_escape_htmltag($rec->intervat_ref) . '</td></tr>';
}
$nbBlock = count($c['blocking']);
print '<tr><td>' . $langs->trans('EmtvabeAlerts') . '</td><td>' . ($nbBlock > 0 ? '<a href="' . $self . '&tab=alerts"><span class="badge badge-danger">' . $nbBlock . '</span> ' . $langs->trans('EmtvabeBlockingAlerts') . '</a>' : img_picto('', 'tick') . ' ' . $langs->trans('EmtvabeNoBlockingAlert'))
	. (($nbWarn = count($c['warnings']) + count($c['checks']) + count($c['changes']) + count($c['notices']) + (empty($c['excluded']) ? 0 : 1)) > 0 ? ' &nbsp; <a href="' . $self . '&tab=alerts">' . $langs->trans('EmtvabeNbWarnings', $nbWarn) . '</a>' : '') . '</td></tr>';
print '</table></div><div class="clearboth"></div><br>';

if ($tab === 'grids') {
	$sections = array(
		'EmtvabeSection2' => array('00', '01', '02', '03', '44', '45', '46', '47', '48', '49'),
		'EmtvabeSection3' => array('81', '82', '83', '84', '85', '86', '87', '88'),
		'EmtvabeSection4' => array('54', '55', '56', '57', '61', '63'),
		'EmtvabeSection5' => array('59', '62', '64'),
		'EmtvabeSection6' => array('71', '72'),
	);
	$computed = $c['result']['computed'];
	$adj = EmtvabeDeclarationService::adjustmentsByGrid($c['adjustments']);
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	foreach ($sections as $title => $list) {
		print '<tr class="liste_titre"><th colspan="2">' . $langs->trans($title) . '</th>';
		if (!$closed) {
			print '<th class="right">' . $langs->trans('EmtvabeComputed') . '</th><th class="right">' . $langs->trans('EmtvabeAdjustment') . '</th><th class="right">' . $langs->trans('EmtvabeCarryIn') . '</th>';
		} else {
			print '<th colspan="3"></th>';
		}
		print '<th class="right">' . $langs->trans('EmtvabeAmount') . '</th></tr>';
		foreach ($list as $g) {
			$final = $grids[$g] ?? null;
			print '<tr class="oddeven"><td class="nowraponall" style="width:60px"><span class="badge badge-secondary">' . $g . '</span></td><td>';
			print in_array($g, array('71', '72'), true) ? dol_escape_htmltag(emtvabe_grid_label($g)) : '<a href="' . $self . '&tab=detail&grid=' . $g . '">' . dol_escape_htmltag(emtvabe_grid_label($g)) . '</a>';
			print '</td>';
			if (!$closed) {
				print '<td class="right">' . (isset($computed[$g]) ? emtvabe_amount($computed[$g]) : '') . '</td>';
				print '<td class="right">' . (isset($adj[$g]) ? emtvabe_amount($adj[$g]) : '') . '</td>';
				print '<td class="right">' . (isset($c['carry_in'][$g]) ? '−' . emtvabe_amount($c['carry_in'][$g]) : '') . (isset($c['result']['carry_out'][$g]) ? ' <span class="opacitymedium" title="' . dol_escape_htmltag($langs->trans('EmtvabeCarryOut')) . '">(→ ' . emtvabe_amount($c['result']['carry_out'][$g]) . ')</span>' : '') . '</td>';
			} else {
				print '<td colspan="3" class="right">' . (isset($c['result']['carry_out'][$g]) ? '<span class="opacitymedium">' . $langs->trans('EmtvabeCarryOut') . ' ' . emtvabe_amount($c['result']['carry_out'][$g]) . '</span>' : '') . '</td>';
			}
			print '<td class="right amount"><strong>' . ($final !== null ? emtvabe_amount($final) : '') . '</strong></td></tr>';
		}
	}
	print '</table></div>';

	print '<div class="tabsAction">';
	if (!$closed) {
		if ($canPrepare) {
			print dolGetButtonAction($langs->trans('EmtvabeDownloadXml'), '', 'default', $self . '&action=savexml&token=' . newToken(), '', $nbBlock === 0, array('attr' => array('title' => $nbBlock ? $langs->trans('EmtvabeErrorBlockingAlerts') : '')));
		}
		if ($canClose) {
			$refusal = $svc->closeRefusal($period, $c, $today);
			print dolGetButtonAction($refusal !== '' ? $langs->trans($refusal) : '', $langs->trans('EmtvabeClosePeriod'), 'default', $self . '&action=close&token=' . newToken(), '', $refusal === '');
		}
	} elseif ($canClose) {
		$last = $svc->latestClosed();
		print dolGetButtonAction($langs->trans('EmtvabeReopenPeriod'), '', 'default', $self . '&action=reopen&token=' . newToken(), '', $last && (int) $last->rowid === (int) $rec->rowid);
	}
	print '</div>';
}

if ($tab === 'detail') {
	print '<form method="GET" action="' . $_SERVER['PHP_SELF'] . '"><input type="hidden" name="period" value="' . $period->key() . '"><input type="hidden" name="tab" value="detail">';
	print $langs->trans('EmtvabeGrid') . ' <select name="grid" class="flat"><option value="">' . $langs->trans('All') . '</option>';
	foreach (EmtvabeGridMapper::GRIDS as $g) {
		if ($g === '71' || $g === '72') {
			continue;
		}
		print '<option value="' . $g . '"' . ($g === $gridFilter ? ' selected' : '') . '>' . $g . ' — ' . dol_escape_htmltag(emtvabe_grid_label($g)) . '</option>';
	}
	print '</select> <input type="submit" class="button smallpaddingimp" value="' . $langs->trans('Filter') . '"></form><br>';

	print '<div class="div-table-responsive"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>' . $langs->trans('Date') . '</th><th>' . $langs->trans('Document') . '</th><th>' . $langs->trans('ThirdParty') . '</th>';
	if (!$closed) {
		print '<th class="right">' . $langs->trans('VATRate') . '</th><th class="right">' . $langs->trans('AmountHT') . '</th><th class="right">' . $langs->trans('AmountVAT') . '</th>';
	}
	print '<th>' . $langs->trans('EmtvabeOperation') . '</th><th>' . $langs->trans('EmtvabeGrids') . '</th><th></th></tr>';
	$sum = 0.0;
	$n = 0;
	if (!$closed) {
		foreach ($c['items'] as $it) {
			$f = $it['fact'];
			$match = $gridFilter === '';
			$cell = array();
			foreach ($it['postings'] as $p) {
				$g = str_pad((string) $p['grid'], 2, '0', STR_PAD_LEFT);
				$cell[] = '<span class="badge badge-secondary">' . $g . '</span> ' . emtvabe_amount($p['amount']);
				if ($g === $gridFilter) {
					$match = true;
					$sum += $p['amount'];
				}
			}
			if (!$match) {
				continue;
			}
			$n++;
			$alert = '';
			foreach ($it['alerts'] as $a) {
				$alert .= ' ' . ($a['level'] === 'block' ? img_error($langs->trans($a['key'])) : img_warning($langs->trans($a['key'])));
			}
			print '<tr class="oddeven"><td class="nowraponall">' . dol_print_date(dol_stringtotime($f->docDate), 'day') . ($f->late ? ' <span class="badge badge-warning" title="' . dol_escape_htmltag($langs->trans('EmtvabeLateHelp')) . '">' . $langs->trans('EmtvabeLateShort') . '</span>' : '') . '</td>';
			print '<td class="nowraponall">' . emtvabe_doc_link($f->sourceType, $f->docId, $f->docRef) . ($f->isCreditNote() ? ' <span class="opacitymedium">(' . $langs->trans('CreditNote') . ')</span>' : '') . '</td>';
			print '<td class="tdoverflowmax200">' . dol_escape_htmltag($seeAll ? $f->socName : '') . ' <span class="opacitymedium">' . dol_escape_htmltag($f->countryCode) . '</span></td>';
			print '<td class="right">' . vatrate((string) $f->rate) . ($f->vatCode !== '' ? ' (' . dol_escape_htmltag($f->vatCode) . ')' : '') . '</td>';
			print '<td class="right">' . emtvabe_amount($f->totalHt) . '</td><td class="right">' . emtvabe_amount($f->totalVat) . '</td>';
			print '<td>' . ($it['code'] !== '' ? dol_escape_htmltag($langs->trans('EmtvabeOp_' . $it['code'])) : '<span class="error">' . $langs->trans('EmtvabeUnclassified') . '</span>') . $alert
				. '<br><span class="opacitymedium small">' . dol_escape_htmltag($langs->trans($it['trace'])) . ($it['profile'] ? ' — ' . dol_escape_htmltag(emtvabe_profile_label($it['profile']['code'], $it['profile'])) : '') . '</span></td>';
			print '<td class="nowraponall">' . implode('<br>', $cell) . '</td>';
			print '<td class="right">' . ($canPrepare ? '<a class="editfielda" href="' . dol_buildpath('/emtvabe/card.php', 1) . '?element=' . $f->sourceType . '&id=' . $f->docId . '">' . img_edit($langs->trans('EmtvabeEditClassification')) . '</a>' : '') . '</td></tr>';
		}
	} else {
		foreach ($c['snapshot'] as $s) {
			$g = $s->grid !== '' ? str_pad((string) $s->grid, 2, '0', STR_PAD_LEFT) : '';
			if ($gridFilter !== '' && $g !== $gridFilter) {
				continue;
			}
			$n++;
			if ($gridFilter !== '') {
				$sum += (float) $s->amount;
			}
			print '<tr class="oddeven"><td>' . dol_print_date($db->jdate($s->doc_date), 'day') . ($s->late ? ' <span class="badge badge-warning">' . $langs->trans('EmtvabeLateShort') . '</span>' : '') . '</td>';
			print '<td>' . emtvabe_doc_link($s->source_type, $s->fk_source, $s->doc_ref) . '</td><td>' . dol_escape_htmltag($seeAll ? (string) $s->socname : '') . '</td>';
			print '<td>' . dol_escape_htmltag($langs->trans('EmtvabeOp_' . $s->operation_code)) . ($s->regularized ? ' <span class="opacitymedium">(' . $langs->trans('EmtvabeRegularized') . ')</span>' : '') . '</td>';
			print '<td>' . ($g !== '' ? '<span class="badge badge-secondary">' . $g . '</span> ' . emtvabe_amount($s->amount) : '') . '</td><td></td></tr>';
		}
	}
	if ($n === 0) {
		print '<tr><td colspan="9"><span class="opacitymedium">' . $langs->trans('NoRecordFound') . '</span></td></tr>';
	} elseif ($gridFilter !== '') {
		print '<tr class="liste_total"><td colspan="' . ($closed ? 4 : 7) . '">' . $langs->trans('Total') . ' ' . $gridFilter . '</td><td class="nowraponall">' . emtvabe_amount($sum) . '</td><td></td></tr>';
	}
	print '</table></div>';
}

if ($tab === 'alerts') {
	$docLink = function ($f) use ($seeAll) {
		return emtvabe_doc_link($f->sourceType, $f->docId, $f->docRef) . ($seeAll ? ' — ' . dol_escape_htmltag($f->socName) : '');
	};
	print '<h3>' . $langs->trans('EmtvabeBlockingAlerts') . '</h3>';
	if (empty($c['blocking'])) {
		print '<p>' . img_picto('', 'tick') . ' ' . $langs->trans('EmtvabeNoBlockingAlert') . '</p>';
	} else {
		print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Description') . '</th><th>' . $langs->trans('Document') . '</th></tr>';
		foreach ($c['blocking'] as $b) {
			$what = isset($b['fact']) ? $docLink($b['fact']) . ' <a href="' . dol_buildpath('/emtvabe/card.php', 1) . '?element=' . $b['fact']->sourceType . '&id=' . $b['fact']->docId . '">' . img_edit($langs->trans('EmtvabeEditClassification')) . '</a>' : (isset($b['grid']) ? $langs->trans('EmtvabeGrid') . ' ' . $b['grid'] . ' = ' . emtvabe_amount($b['amount']) : '');
			print '<tr class="oddeven"><td>' . img_error() . ' ' . $langs->trans($b['key']) . '</td><td>' . $what . '</td></tr>';
		}
		print '</table>';
	}
	if (!empty($c['changes'])) {
		print '<h3>' . $langs->trans('EmtvabeChangesAfterClosing') . '</h3><p class="opacitymedium">' . $langs->trans('EmtvabeChangesHelp') . '</p>';
		print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Document') . '</th><th>' . $langs->trans('EmtvabeClosedReturn') . '</th><th>' . $langs->trans('Description') . '</th><th>' . $langs->trans('EmtvabeDifference') . '</th></tr>';
		foreach ($c['changes'] as $ch) {
			$delta = array();
			foreach ($ch['delta'] as $g => $v) {
				$delta[] = '<span class="badge badge-secondary">' . str_pad((string) $g, 2, '0', STR_PAD_LEFT) . '</span> ' . emtvabe_amount($v);
			}
			print '<tr class="oddeven"><td>' . emtvabe_doc_link($ch['source_type'], $ch['doc_id'], $ch['doc_ref']) . '</td><td>' . dol_escape_htmltag($ch['decl_ref']) . '</td><td>' . $langs->trans($ch['reason']) . '</td><td>' . implode('<br>', $delta) . '</td></tr>';
		}
		print '</table>';
		if ($canPrepare) {
			print '<form method="POST" action="' . $self . '&tab=alerts" class="tabsAction"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="setapplychanges">';
			print '<input type="submit" class="butAction" value="' . dol_escape_htmltag($langs->trans('EmtvabeApplyChanges')) . '"></form>';
		}
	}
	print '<h3>' . $langs->trans('EmtvabeWarnings') . '</h3>';
	$any = false;
	foreach ($c['checks'] as $w) {
		$any = true;
		print '<p>' . img_warning() . ' ' . $langs->trans($w['key']) . ($w['key'] === 'EmtvabeCheck54' && $w['detail'] !== '' ? ' <span class="opacitymedium">(' . dol_escape_htmltag($w['detail']) . ')</span>' : '') . '</p>';
	}
	foreach ($c['notices'] as $k) {
		$any = true;
		print '<p>' . img_picto('', 'info') . ' ' . $langs->trans($k) . '</p>';
	}
	if (!empty($c['warnings'])) {
		$any = true;
		print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Description') . '</th><th>' . $langs->trans('Document') . '</th></tr>';
		foreach ($c['warnings'] as $w) {
			print '<tr class="oddeven"><td>' . img_warning() . ' ' . $langs->trans($w['key']) . '</td><td>' . $docLink($w['fact']) . ' <a href="' . dol_buildpath('/emtvabe/card.php', 1) . '?element=' . $w['fact']->sourceType . '&id=' . $w['fact']->docId . '">' . img_edit($langs->trans('EmtvabeEditClassification')) . '</a></td></tr>';
		}
		print '</table>';
	}
	if (!empty($c['excluded'])) {
		$any = true;
		print '<p>' . img_warning() . ' ' . $langs->trans('EmtvabeExcludedDocuments') . ' ';
		$l = array();
		foreach ($c['excluded'] as $e) {
			$l[] = emtvabe_doc_link($e['type'], $e['id'], $e['ref']) . ' <span class="opacitymedium">(' . $langs->trans($e['status'] === 0 ? 'Draft' : 'Abandoned') . ')</span>';
		}
		print implode(', ', $l) . '</p>';
	}
	if (!$any && empty($c['changes'])) {
		print '<p class="opacitymedium">' . $langs->trans('EmtvabeNoWarning') . '</p>';
	}
}

if ($tab === 'adjust') {
	print '<p class="opacitymedium">' . $langs->trans('EmtvabeAdjustmentsHelp') . '</p>';
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('EmtvabeGrid') . '</th><th class="right">' . $langs->trans('Amount') . '</th><th>' . $langs->trans('EmtvabeReason') . '</th><th>' . $langs->trans('Author') . '</th><th>' . $langs->trans('Date') . '</th><th></th></tr>';
	foreach ($c['adjustments'] as $a) {
		print '<tr class="oddeven"><td><span class="badge badge-secondary">' . dol_escape_htmltag($a->grid) . '</span> ' . dol_escape_htmltag(emtvabe_grid_label($a->grid)) . '</td><td class="right">' . emtvabe_amount($a->amount) . '</td>';
		print '<td>' . dol_escape_htmltag($a->label) . '</td><td>' . dol_escape_htmltag((string) $a->login) . '</td><td>' . dol_print_date($db->jdate($a->datec), 'dayhour') . '</td>';
		print '<td class="right">' . (!$closed && $canPrepare && empty($a->fk_declaration_source) ? '<a href="' . $self . '&tab=adjust&action=deladjust&adjid=' . (int) $a->rowid . '&token=' . newToken() . '">' . img_delete() . '</a>' : '') . '</td></tr>';
	}
	if (empty($c['adjustments'])) {
		print '<tr><td colspan="6"><span class="opacitymedium">' . $langs->trans('NoRecordFound') . '</span></td></tr>';
	}
	print '</table>';
	if (!$closed && $canPrepare) {
		print '<br><form method="POST" action="' . $self . '"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="addadjust"><input type="hidden" name="tab" value="adjust">';
		print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="4">' . $langs->trans('EmtvabeAddAdjustment') . '</th></tr><tr class="oddeven"><td><select name="adjgrid" class="flat">';
		foreach (EmtvabeGridMapper::GRIDS as $g) {
			if ($g === '71' || $g === '72') {
				continue;
			}
			print '<option value="' . $g . '">' . $g . ' — ' . dol_escape_htmltag(emtvabe_grid_label($g)) . '</option>';
		}
		print '</select></td><td><input type="text" name="amount" class="flat maxwidth100" placeholder="-12.50"></td><td><input type="text" name="label" class="flat minwidth300" placeholder="' . dol_escape_htmltag($langs->trans('EmtvabeReasonPlaceholder')) . '"></td>';
		print '<td><input type="submit" class="button" value="' . $langs->trans('Add') . '"></td></tr></table></form>';
	}
}

if ($tab === 'files') {
	print '<form method="POST" action="' . $self . '"><input type="hidden" name="token" value="' . newToken() . '"><input type="hidden" name="action" value="saveoptions">';
	print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="2">' . $langs->trans('EmtvabeReturnOptions') . '</th></tr>';
	$isLast = ($period->type === 'M' && $period->num === 12) || ($period->type === 'Q' && $period->num === 4);
	$dis = ($closed || !$canPrepare) ? ' disabled' : '';
	print '<tr class="oddeven"><td class="titlefield">' . $langs->trans('EmtvabeAskRestitution') . '</td><td><input type="checkbox" name="ask_restitution" value="1"' . ($rec && $rec->ask_restitution ? ' checked' : '') . $dis . '> <span class="opacitymedium">' . $langs->trans('EmtvabeAskRestitutionHelp') . '</span></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeClientListingNihil') . '</td><td><input type="checkbox" name="client_listing_nihil" value="1"' . ($rec && $rec->client_listing_nihil ? ' checked' : '') . $dis . ($isLast ? '' : ' disabled') . '> <span class="opacitymedium">' . $langs->trans('EmtvabeClientListingNihilHelp') . '</span></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeIntervatRef') . '</td><td><input type="text" class="flat minwidth200" name="intervat_ref" value="' . dol_escape_htmltag($rec ? (string) $rec->intervat_ref : '') . '"' . ($canPrepare ? '' : ' disabled') . '></td></tr>';
	print '</table>';
	if ($canPrepare) {
		print '<div class="center"><input type="submit" class="button" value="' . $langs->trans('Save') . '"></div>';
	}
	print '</form><br>';

	print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="2">' . $langs->trans('EmtvabeFiles') . '</th></tr>';
	print '<tr class="oddeven"><td class="titlefield">' . $langs->trans('EmtvabeXmlIntervat') . '</td><td>';
	if ($canPrepare && $nbBlock === 0) {
		print '<a class="button smallpaddingimp" href="' . $self . '&action=savexml&token=' . newToken() . '">' . img_picto('', 'download', 'class="pictofixedwidth"') . $langs->trans('EmtvabeDownloadXml') . '</a>';
	} else {
		print '<span class="opacitymedium">' . $langs->trans($nbBlock ? 'EmtvabeErrorBlockingAlerts' : 'NotEnoughPermissions') . '</span>';
	}
	if ($rec && $rec->xml_sha256) {
		print '<br><span class="opacitymedium small">' . dol_escape_htmltag($rec->xml_filename) . ' — sha256 ' . dol_escape_htmltag($rec->xml_sha256) . '</span>';
	}
	print '<br><span class="opacitymedium small">' . $langs->trans('EmtvabeXmlHelp') . '</span></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeForAccountant') . '</td><td><a class="button smallpaddingimp" href="' . $self . '&action=pdf&token=' . newToken() . '">' . img_picto('', 'pdf', 'class="pictofixedwidth"') . 'PDF</a> ';
	print '<a class="button smallpaddingimp" href="' . $self . '&action=csv&token=' . newToken() . '">' . img_picto('', 'fa-file-csv', 'class="pictofixedwidth"') . 'CSV</a></td></tr>';
	print '<tr class="oddeven"><td>' . $langs->trans('EmtvabeMenuIntra') . '</td><td><a href="' . dol_buildpath('/emtvabe/intracom.php', 1) . '?period=' . $period->key() . '">' . $langs->trans('EmtvabeOpen') . '</a></td></tr>';
	print '</table>';
}

if ($tab === 'journal') {
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>' . $langs->trans('Date') . '</th><th>' . $langs->trans('Event') . '</th><th>' . $langs->trans('Description') . '</th><th>' . $langs->trans('User') . '</th></tr>';
	$events = $rec ? $svc->events((int) $rec->rowid) : array();
	foreach ($events as $e) {
		print '<tr class="oddeven"><td class="nowraponall">' . dol_print_date($db->jdate($e->datec), 'dayhour') . '</td><td>' . $langs->trans('EmtvabeEvent_' . $e->code) . '</td><td>' . dol_escape_htmltag((string) $e->label) . '</td><td>' . dol_escape_htmltag((string) $e->login) . '</td></tr>';
	}
	if (empty($events)) {
		print '<tr><td colspan="4"><span class="opacitymedium">' . $langs->trans('NoRecordFound') . '</span></td></tr>';
	}
	print '</table>';
}

print dol_get_fiche_end();
print emtvabe_disclaimer();

llxFooter();
$db->close();
