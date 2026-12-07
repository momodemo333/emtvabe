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
 * \file    class/emtvabeinvoicetax.class.php
 * \ingroup emtvabe
 * \brief   Public read-only API (EXPERIMENTAL in 1.1.0, frozen in 1.2): the
 *          Belgian VAT treatment emtvabe gives a customer invoice, for other
 *          modules (e-invoicing, Peppol…). Never writes to the database.
 *
 * Use: if (isModEnabled('emtvabe') && dol_include_once('/emtvabe/class/emtvabeinvoicetax.class.php')
 *          && class_exists('EmtvabeInvoiceTax')) { $b = EmtvabeInvoiceTax::breakdown($db, $id, $langs); }
 */

dol_include_once('/emtvabe/class/emtvabedeclarationservice.class.php');
dol_include_once('/emtvabe/class/actions_emtvabe.class.php');
dol_include_once('/emtvabe/class/emtvabementionresolver.class.php');

class EmtvabeInvoiceTax
{
	const API_VERSION = 1;

	/**
	 * Treatment of each line.
	 *
	 * @param DoliDB $db        Database handler
	 * @param int    $invoiceId Customer invoice (any status)
	 * @return array<int,array{operation:string,origin:string,category:string,vatex:string,rate:float,base:float,mention:string,alerts:array<int,array{level:string,key:string}>}>
	 *         by line id; operation '' when the line cannot be classified (blocking alert);
	 *         category '' for a line left out (title, discount from a credit note)
	 */
	public static function lines($db, $invoiceId)
	{
		global $conf;
		$svc = new EmtvabeDeclarationService($db, $conf->entity);
		$b = $svc->builder();
		$out = array();
		foreach ($svc->repo->sales('', '', array(), null, (int) $invoiceId) as $f) {
			$it = $b->item($f);
			$out[$f->lineId] = array(
				'operation' => $it['code'],
				'origin' => $it['trace'],
				'category' => $it['category'],
				'vatex' => $it['vatex'],
				'rate' => (float) $f->rate,
				'base' => (float) $f->totalHt,
				'mention' => isset(EmtvabeMentionResolver::BY_CODE[$it['code']]) ? EmtvabeMentionResolver::BY_CODE[$it['code']] : ($it['code'] === EmtvabeClassifier::S_FRANCHISE ? 'FRANCHISE' : ''),
				'alerts' => $it['alerts'],
			);
		}
		return $out;
	}

	/**
	 * What to write in the VAT breakdown (UBL TaxSubtotal): one entry per
	 * category, rate and VATEX code.
	 *
	 * @param DoliDB    $db          Database handler
	 * @param int       $invoiceId   Customer invoice
	 * @param Translate $outputlangs Language of the document
	 * @return array<int,array{category:string,rate:float,base:float,vatex:string,reason:string,line_ids:int[],mixed_reasons:bool}>
	 *         category '' for lines emtvabe cannot classify (blocking alert);
	 *         reason: text of the mention, never empty for category E;
	 *         mixed_reasons: several exemption
	 *         reasons in category E on the invoice (EN 16931 accepts one)
	 */
	public static function breakdown($db, $invoiceId, $outputlangs)
	{
		$groups = array();
		$exempt = array();
		foreach (self::lines($db, $invoiceId) as $lineId => $l) {
			if ($l['operation'] === EmtvabeClassifier::S_IGNORE) {
				continue; // title line, discount from a credit note, not declared
			}
			// A line emtvabe cannot classify (blocking alert) stays in the
			// breakdown with an empty category, so that the bases add up
			$k = $l['category'] . '|' . sprintf('%.3f', $l['rate']) . '|' . $l['vatex'];
			if (!isset($groups[$k])) {
				$reason = '';
				if (!in_array($l['category'], array('S', 'Z'), true) && $l['mention'] !== '') {
					$reason = ActionsEmtvabe::mentionText($l['mention'], $outputlangs);
				}
				$groups[$k] = array('category' => $l['category'], 'rate' => $l['rate'], 'base' => 0.0, 'vatex' => $l['vatex'], 'reason' => $reason, 'line_ids' => array(), 'mixed_reasons' => false);
			}
			$groups[$k]['base'] += $l['base'];
			$groups[$k]['line_ids'][] = (int) $lineId;
			if ($l['category'] === 'E') {
				$exempt[$l['vatex'] . '|' . $l['mention']] = true; // same key as EmtvabeMentionResolver::groups()
			}
		}
		$out = array();
		foreach ($groups as $g) {
			$g['base'] = round($g['base'], 2);
			$g['mixed_reasons'] = $g['category'] === 'E' && count($exempt) > 1;
			if ($g['category'] === 'E' && $g['reason'] === '') {
				$g['reason'] = $outputlangs->transnoentities('EmtvabeReasonExempt');
			}
			$out[] = $g;
		}
		return $out;
	}

	/**
	 * Mentions to print or to put in the document note (UBL BT-22).
	 *
	 * @param DoliDB    $db          Database handler
	 * @param int       $invoiceId   Customer invoice
	 * @param Translate $outputlangs Language of the document
	 * @return string[]
	 */
	public static function notes($db, $invoiceId, $outputlangs)
	{
		return ActionsEmtvabe::mentionsOf($db, (int) $invoiceId, $outputlangs)['texts'];
	}

	/**
	 * Category and VATEX code of an operation, without database.
	 *
	 * @param string $operation Operation code (S_…)
	 * @param string $lineVatex VATEX of the rate of the line
	 * @return array{category:string,vatex:string,conflict:bool}
	 */
	public static function forOperation($operation, $lineVatex = '')
	{
		return EmtvabeVatexResolver::forOperation($operation, $lineVatex);
	}
}
