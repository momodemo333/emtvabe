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
 * \file    class/emtvabelistingbuilder.class.php
 * \ingroup emtvabe
 * \brief   Aggregation of classified sales into the intra-community listing
 *          (codes L / T / S, corrections) and the annual client listing
 *          (Belgian VAT numbers, threshold of 250 EUR). Pure class.
 */

require_once __DIR__ . '/emtvabeclassifier.class.php';
require_once __DIR__ . '/emtvabeperiod.class.php';
require_once __DIR__ . '/emtvabevatnumber.class.php';

class EmtvabeListingBuilder
{
	/** Threshold of the annual client listing (strictly more than, excl. VAT) */
	const CLIENT_LISTING_THRESHOLD = 250.0;

	const ICO_LETTERS = array(
		EmtvabeClassifier::S_IC_GOODS => 'L',
		EmtvabeClassifier::S_IC_TRIANGULAR => 'T',
		EmtvabeClassifier::S_IC_SERVICES => 'S',
	);

	/**
	 * Intra-community listing of a period.
	 *
	 * @param array<int,array{fact:EmtvabeLineFact,code:string}> $items  Classified sale lines of the period
	 * @param EmtvabePeriod                                         $period Period of the listing
	 * @param array<int,array<string,mixed>>                        $extra  Correction lines already computed (changes after closing):
	 *                                                                      country, number, code, amount, correcting, socid, soc
	 * @return array{lines:array<int,array<string,mixed>>,errors:array<int,array<string,mixed>>,total:float}
	 */
	public static function intra(array $items, EmtvabePeriod $period, array $extra = array())
	{
		$groups = array();
		$errors = array();
		foreach ($extra as $x) {
			$correcting = $x['correcting'] instanceof EmtvabePeriod ? $x['correcting'] : null;
			$k = $x['country'] . '|' . $x['number'] . '|' . $x['code'] . '|' . ($correcting ? $correcting->key() : '');
			if (!isset($groups[$k])) {
				$groups[$k] = array('country' => $x['country'], 'number' => $x['number'], 'code' => $x['code'], 'amount' => 0.0,
					'correcting' => $correcting, 'socid' => (int) ($x['socid'] ?? 0), 'soc' => (string) ($x['soc'] ?? ''), 'docs' => array());
			}
			$groups[$k]['amount'] += (float) $x['amount'];
		}
		foreach ($items as $it) {
			$f = $it['fact'];
			$code = $it['code'];
			if (!isset(self::ICO_LETTERS[$code])) {
				continue;
			}
			$s = EmtvabeVatNumber::split($f->vatNumber, $f->countryCode);
			if ($s['number'] === '' || !in_array($s['prefix'], EmtvabeVatNumber::INTERVAT_ICO_COUNTRIES, true) || strlen($s['number']) > 12) {
				$errors[] = array('key' => 'EmtvabeAlertIcoVatNumber', 'socid' => $f->socId, 'soc' => $f->socName, 'doc' => $f->docRef, 'docid' => $f->docId);
				continue;
			}
			$correcting = null;
			if ($f->late && $f->docDate !== '' && $f->docDate < $period->start()) {
				// Invoice dated in a period already filed: correction of that period.
				$correcting = EmtvabePeriod::containing($period->type, $f->docDate);
			} elseif ($f->isCreditNote() && $f->originDate !== '' && !$period->contains($f->originDate) && $f->originDate < $period->start()) {
				$correcting = EmtvabePeriod::containing($period->type, $f->originDate);
			}
			$letter = self::ICO_LETTERS[$code];
			$k = $s['prefix'] . '|' . $s['number'] . '|' . $letter . '|' . ($correcting ? $correcting->key() : '');
			if (!isset($groups[$k])) {
				$groups[$k] = array('country' => $s['prefix'], 'number' => $s['number'], 'code' => $letter, 'amount' => 0.0,
					'correcting' => $correcting, 'socid' => $f->socId, 'soc' => $f->socName, 'docs' => array());
			}
			$groups[$k]['amount'] += (float) $f->totalHt;
			$groups[$k]['docs'][$f->docId] = $f->docRef;
		}
		$lines = array();
		$total = 0.0;
		ksort($groups);
		foreach ($groups as $g) {
			$g['amount'] = round($g['amount'], 2);
			if (abs($g['amount']) < 0.005) {
				continue;
			}
			$total += $g['amount'];
			$lines[] = $g;
		}
		return array('lines' => $lines, 'errors' => $errors, 'total' => round($total, 2));
	}

	/**
	 * Annual client listing.
	 *
	 * @param array<int,array{fact:EmtvabeLineFact,code:string}> $items Classified sale lines of the year
	 * @param int                                                 $year  Year
	 * @return array{clients:array<int,array<string,mixed>>,missing:array<int,array<string,mixed>>,turnover:float,vat:float,unclassified:int}
	 *         missing = Belgian business customers above the threshold without a usable VAT number;
	 *         unclassified = number of lines left out because they are not classified yet.
	 */
	public static function clients(array $items, $year)
	{
		$byNumber = array();
		$missing = array();
		$unclassified = 0;
		foreach ($items as $it) {
			$f = $it['fact'];
			if ($it['code'] === '') {
				$unclassified++;
				continue;
			}
			if ($it['code'] === EmtvabeClassifier::S_IGNORE) {
				continue;
			}
			$s = EmtvabeVatNumber::split($f->vatNumber, $f->countryCode);
			$isBe = $s['prefix'] === 'BE' && preg_match('/^[01][0-9]{9}$/', $s['number']);
			if (!$isBe) {
				if (EmtvabeVatNumber::prefixOfCountry($f->countryCode) === 'BE' && !$f->isPrivate && EmtvabeVatNumber::clean($f->vatNumber) === '') {
					$k = (int) $f->socId;
					if (!isset($missing[$k])) {
						$missing[$k] = array('socid' => $f->socId, 'soc' => $f->socName, 'turnover' => 0.0);
					}
					$missing[$k]['turnover'] += (float) $f->totalHt;
				}
				continue;
			}
			$k = $s['number'];
			if (!isset($byNumber[$k])) {
				$byNumber[$k] = array('number' => $k, 'turnover' => 0.0, 'vat' => 0.0, 'prior' => false, 'socid' => $f->socId, 'soc' => $f->socName);
			}
			$byNumber[$k]['turnover'] += (float) $f->totalHt;
			$byNumber[$k]['vat'] += (float) $f->totalVat;
			if ($f->isCreditNote() && $f->originDate !== '' && (int) substr($f->originDate, 0, 4) < (int) $year) {
				$byNumber[$k]['prior'] = true;
			}
		}
		ksort($byNumber);
		$clients = array();
		$sumT = 0.0;
		$sumV = 0.0;
		foreach ($byNumber as $c) {
			$c['turnover'] = round($c['turnover'], 2);
			$c['vat'] = round($c['vat'], 2);
			// Over 250 EUR, or always when a credit note relates to an earlier year (directives 725, note 10).
			if ($c['turnover'] > self::CLIENT_LISTING_THRESHOLD || $c['prior']) {
				$clients[] = $c;
				$sumT += $c['turnover'];
				$sumV += $c['vat'];
			}
		}
		$missingOut = array();
		foreach ($missing as $m) {
			if (round($m['turnover'], 2) > self::CLIENT_LISTING_THRESHOLD) {
				$m['turnover'] = round($m['turnover'], 2);
				$missingOut[] = $m;
			}
		}
		return array('clients' => $clients, 'missing' => $missingOut, 'turnover' => round($sumT, 2), 'vat' => round($sumV, 2), 'unclassified' => $unclassified);
	}

	/**
	 * Turnover made in Belgium (franchise scheme: element TurnOver of the
	 * client listing). Intra-community and export operations are left out.
	 *
	 * @param array<int,array{fact:EmtvabeLineFact,code:string}> $items Classified sale lines of the year
	 * @return float
	 */
	public static function belgianTurnover(array $items)
	{
		$codes = array(EmtvabeClassifier::S_FRANCHISE, EmtvabeClassifier::S_BE_06, EmtvabeClassifier::S_BE_12, EmtvabeClassifier::S_BE_21,
			EmtvabeClassifier::S_BE_ZERO, EmtvabeClassifier::S_COCONTRACTANT, EmtvabeClassifier::S_EXEMPT_44);
		$t = 0.0;
		foreach ($items as $it) {
			if (in_array($it['code'], $codes, true)) {
				$t += (float) $it['fact']->totalHt;
			}
		}
		return round($t, 2);
	}
}
