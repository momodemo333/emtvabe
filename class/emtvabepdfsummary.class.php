<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

// Not a page: nothing to run when the file is requested directly.
if (!defined('DOL_VERSION') && PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}

/**
 * \file    class/emtvabepdfsummary.class.php
 * \ingroup emtvabe
 * \brief   PDF summary of a return for the accountant: grids, adjustments,
 *          list of the document lines retained.
 */

require_once DOL_DOCUMENT_ROOT . '/core/lib/pdf.lib.php';
dol_include_once('/emtvabe/lib/emtvabe.lib.php');

class EmtvabePdfSummary
{
	/**
	 * @param EmtvabePeriod                     $period    Period
	 * @param array<string,mixed>               $c         Result of EmtvabeDeclarationService::compute()
	 * @param array<int,array<string,mixed>>    $rows      Detail rows
	 * @param array<string,string>              $declarant Declarant
	 * @param Translate                         $langs     Language
	 * @return string PDF content
	 */
	public static function build(EmtvabePeriod $period, array $c, array $rows, array $declarant, $langs)
	{
		$pdf = pdf_getInstance('A4');
		$pdf->SetAutoPageBreak(true, 15);
		$pdf->SetMargins(12, 12, 12);
		if (method_exists($pdf, 'setPrintHeader')) {
			$pdf->setPrintHeader(false);
			$pdf->setPrintFooter(false);
		}
		$font = pdf_getPDFFont($langs);
		$pdf->SetCreator('emtvabe');
		$pdf->SetTitle($langs->transnoentities('EmtvabeReturnOf', emtvabe_period_label($period)));
		$pdf->AddPage();

		$pdf->SetFont($font, 'B', 14);
		$pdf->MultiCell(0, 7, $langs->transnoentities('EmtvabeReturnOf', emtvabe_period_label($period)), 0, 'L');
		$pdf->SetFont($font, '', 9);
		$closed = !empty($c['closed']);
		$pdf->MultiCell(0, 5, $declarant['name'] . ' — BE' . EmtvabeVatNumber::belgianDigits($declarant['vat']) . "\n"
			. dol_print_date(dol_stringtotime($period->start()), 'day', false, $langs) . ' – ' . dol_print_date(dol_stringtotime($period->end()), 'day', false, $langs)
			. ' — ' . $langs->transnoentities($closed ? 'EmtvabeStatusClosed' : 'EmtvabeStatusOpen')
			. ' — ' . $langs->transnoentities('EmtvabePrintedOn', dol_print_date(dol_now(), 'dayhour', false, $langs)), 0, 'L');
		$pdf->Ln(2);

		$pdf->SetFont($font, 'B', 10);
		$pdf->Cell(0, 6, $langs->transnoentities('EmtvabeGrids'), 0, 1);
		$pdf->SetFont($font, '', 9);
		foreach ($c['result']['grids'] as $g => $v) {
			$g = str_pad((string) $g, 2, '0', STR_PAD_LEFT);
			$pdf->Cell(12, 5, $g, 'B');
			$pdf->Cell(140, 5, dol_trunc($langs->transnoentities('EmtvabeGrid' . $g), 95), 'B');
			$pdf->Cell(34, 5, price((float) $v, 0, $langs, 1, -1, 2), 'B', 1, 'R');
		}
		if (!empty($c['adjustments'])) {
			$pdf->Ln(3);
			$pdf->SetFont($font, 'B', 10);
			$pdf->Cell(0, 6, $langs->transnoentities('EmtvabeTabAdjustments'), 0, 1);
			$pdf->SetFont($font, '', 9);
			foreach ($c['adjustments'] as $a) {
				$pdf->Cell(12, 5, $a->grid, 'B');
				$pdf->Cell(140, 5, dol_trunc((string) $a->label, 95), 'B');
				$pdf->Cell(34, 5, price((float) $a->amount, 0, $langs, 1, -1, 2), 'B', 1, 'R');
			}
		}
		if (!empty($c['blocking'])) {
			$pdf->Ln(3);
			$pdf->SetTextColor(200, 0, 0);
			$pdf->MultiCell(0, 5, $langs->transnoentities('EmtvabePdfBlocking', count($c['blocking'])), 0, 'L');
			$pdf->SetTextColor(0, 0, 0);
		}

		$pdf->Ln(4);
		$pdf->SetFont($font, 'B', 10);
		$pdf->Cell(0, 6, $langs->transnoentities('EmtvabeTabDetail'), 0, 1);
		$pdf->SetFont($font, 'B', 7);
		$w = array(18, 34, 52, 34, 10, 20, 18);
		$head = array('Date', $langs->transnoentities('Document'), $langs->transnoentities('ThirdParty'), $langs->transnoentities('EmtvabeOperation'), $langs->transnoentities('EmtvabeGrid'), $langs->transnoentities('Amount'), '');
		foreach ($head as $i => $h) {
			$pdf->Cell($w[$i], 5, $h, 'B', 0, $i === 5 ? 'R' : 'L');
		}
		$pdf->Ln();
		$pdf->SetFont($font, '', 7);
		foreach ($rows as $r) {
			if ($r['grid'] === '') {
				continue;
			}
			$pdf->Cell($w[0], 4, dol_print_date(dol_stringtotime($r['date']), 'day', false, $langs), 0);
			$pdf->Cell($w[1], 4, dol_trunc((string) $r['ref'], 24), 0);
			$pdf->Cell($w[2], 4, dol_trunc((string) $r['soc'], 36), 0);
			$pdf->Cell($w[3], 4, dol_trunc($langs->transnoentities('EmtvabeOp_' . $r['code']), 24), 0);
			$pdf->Cell($w[4], 4, str_pad((string) $r['grid'], 2, '0', STR_PAD_LEFT), 0);
			$pdf->Cell($w[5], 4, price((float) $r['amount'], 0, $langs, 1, -1, 2), 0, 0, 'R');
			$pdf->Cell($w[6], 4, $r['late'] ? $langs->transnoentities('EmtvabeLateShort') : '', 0, 1);
		}
		$pdf->Ln(4);
		$pdf->SetFont($font, 'I', 7);
		$pdf->MultiCell(0, 4, $langs->transnoentities('EmtvabeDisclaimer'), 0, 'L');
		return $pdf->Output('', 'S');
	}
}
