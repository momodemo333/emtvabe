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
 * \file    class/emtvabegridmapper.class.php
 * \ingroup emtvabe
 * \brief   Turns a classified line into amounts per grid of the Belgian
 *          periodic VAT return (form 625). Pure class.
 *
 * Sources: notice 625 (cadres II to VI) and the detailed notice of the SPF
 * Finances (2014, n° 98, 134, 141, 147, 161, 163, 230, 231).
 *
 * Sign conventions
 * - Credit notes (invoice type 2) never reduce the output grids: they go to
 *   48 / 49 and their VAT to 64 (sales), or reduce 81-83 / 86-88 and are also
 *   shown in 84 / 85 with their VAT in 63 (purchases).
 * - A negative line inside an ordinary invoice (discount, deduction of a
 *   deposit) lowers the taxable amount of that invoice (art. 28, 2° of the VAT
 *   Code: price reductions granted when the operation takes place): it nets
 *   the same grids, it is not a credit note.
 */

require_once __DIR__ . '/emtvabeclassifier.class.php';

class EmtvabeGridMapper
{
	/** Grids of the return accepted by Intervat (NewTVA-in_v0_9.xsd) */
	const GRIDS = array('00', '01', '02', '03', '44', '45', '46', '47', '48', '49', '81', '82', '83', '84', '85', '86', '87', '88',
		'54', '55', '56', '57', '61', '63', '59', '62', '64', '71', '72');

	/** Input grids where credit notes received are deducted, with carry-over of a negative result */
	const CARRY_GRIDS = array('81', '82', '83', '86', '87', '88');

	/** Default reverse-charge rate when nothing else is known */
	const DEFAULT_RC_RATE = 21.0;

	/** @var bool Regularise VAT of credit notes on reverse-charged purchases in 61 / 62 */
	private $regularizeRc;

	/**
	 * @param array<string,mixed> $options regularize_rc (bool)
	 */
	public function __construct(array $options = array())
	{
		$this->regularizeRc = !empty($options['regularize_rc']);
	}

	/**
	 * Default purchase profiles (grid, deductible percent). Values a user must
	 * confirm with an accountant; they can be changed in the setup.
	 *
	 * @return array<string,array{grid:string,pct:float,rc_rate:float|null}>
	 */
	public static function defaultProfiles()
	{
		return array(
			'GOODS' => array('grid' => '81', 'pct' => 100.0, 'rc_rate' => null),
			'SERVICES' => array('grid' => '82', 'pct' => 100.0, 'rc_rate' => null),
			'INVEST' => array('grid' => '83', 'pct' => 100.0, 'rc_rate' => null),
			'CAR_COSTS' => array('grid' => '82', 'pct' => 50.0, 'rc_rate' => null),
			'CAR_BUY' => array('grid' => '83', 'pct' => 50.0, 'rc_rate' => null),
			'RESTAURANT' => array('grid' => '82', 'pct' => 0.0, 'rc_rate' => null),
			'NONDEDUCT' => array('grid' => '82', 'pct' => 0.0, 'rc_rate' => null),
			'EXCLUDE' => array('grid' => '', 'pct' => 0.0, 'rc_rate' => null),
		);
	}

	/**
	 * Reverse-charge rate for a line: line override > product rate (6/12/21) >
	 * profile rate > 21 %.
	 *
	 * @param EmtvabeLineFact               $f       Line
	 * @param array<string,mixed>|null      $profile Profile
	 * @return float
	 */
	public static function rcRate(EmtvabeLineFact $f, $profile = null)
	{
		if ($f->rcRateOverride !== null && $f->rcRateOverride !== '' && (float) $f->rcRateOverride >= 0) {
			return (float) $f->rcRateOverride;
		}
		if ($f->reverseCharge && (float) $f->rate > 0) {
			return (float) $f->rate; // rate typed on a line flagged reverse charge
		}
		if ($f->productRate !== null && in_array((string) (int) round((float) $f->productRate), array('6', '12', '21'), true)
			&& abs((float) $f->productRate - round((float) $f->productRate)) < 0.0001) {
			return (float) $f->productRate;
		}
		if (is_array($profile) && isset($profile['rc_rate']) && $profile['rc_rate'] !== null && $profile['rc_rate'] !== '') {
			return (float) $profile['rc_rate'];
		}
		return self::DEFAULT_RC_RATE;
	}

	/**
	 * Amounts per grid for one line (not rounded).
	 *
	 * @param string                   $code    Operation code
	 * @param EmtvabeLineFact          $f       Line
	 * @param array<string,mixed>|null $profile Purchase profile (grid, pct, rc_rate)
	 * @return array<int,array{grid:string,amount:float}>
	 */
	public function postings($code, EmtvabeLineFact $f, $profile = null)
	{
		$out = array();
		$add = function ($grid, $amount) use (&$out) {
			if (abs($amount) > 0.0000001) {
				$out[] = array('grid' => $grid, 'amount' => (float) $amount);
			}
		};
		$ht = (float) $f->totalHt;
		$vat = (float) $f->totalVat;
		$credit = $f->isCreditNote();

		if ($f->direction === EmtvabeLineFact::SALE) {
			$c = -$ht; // amount of a credit note, positive
			$cv = -$vat;
			switch ($code) {
				case EmtvabeClassifier::S_BE_06:
				case EmtvabeClassifier::S_BE_12:
				case EmtvabeClassifier::S_BE_21:
					if ($credit) {
						$add('49', $c);
						$add('64', $cv);
					} else {
						$add(array(EmtvabeClassifier::S_BE_06 => '01', EmtvabeClassifier::S_BE_12 => '02', EmtvabeClassifier::S_BE_21 => '03')[$code], $ht);
						$add('54', $vat);
					}
					break;
				case EmtvabeClassifier::S_BE_ZERO:
				case EmtvabeClassifier::S_EXEMPT_44:
					$credit ? $add('49', $c) : $add('00', $ht);
					break;
				case EmtvabeClassifier::S_COCONTRACTANT:
					$credit ? $add('49', $c) : $add('45', $ht);
					break;
				case EmtvabeClassifier::S_IC_GOODS:
				case EmtvabeClassifier::S_IC_TRIANGULAR:
					$credit ? $add('48', $c) : $add('46', $ht);
					break;
				case EmtvabeClassifier::S_IC_SERVICES:
					$credit ? $add('48', $c) : $add('44', $ht);
					break;
				case EmtvabeClassifier::S_EXPORT:
				case EmtvabeClassifier::S_NONEU_SERVICES:
					$credit ? $add('49', $c) : $add('47', $ht);
					break;
			}
			return $out;
		}

		// Purchases
		if ($code === EmtvabeClassifier::P_IGNORE || $code === '') {
			return $out;
		}
		$g = (is_array($profile) && !empty($profile['grid'])) ? (string) $profile['grid'] : ((int) $f->productType === 0 ? '81' : '82');
		$d = (is_array($profile) && isset($profile['pct'])) ? max(0.0, min(100.0, (float) $profile['pct'])) / 100 : 1.0;
		$rc = self::rcRate($f, $profile) / 100;
		$vc = $ht * $rc; // reverse-charged VAT, signed like the line

		$rcGrids = array(
			EmtvabeClassifier::P_COCONTRACTANT => array('87', '56', '85'),
			EmtvabeClassifier::P_NONEU_SERVICES => array('87', '56', '85'),
			EmtvabeClassifier::P_IMPORT_DEFERRED => array('87', '57', '85'),
			EmtvabeClassifier::P_IC_GOODS => array('86', '55', '84'),
			EmtvabeClassifier::P_IC_SERVICES => array('88', '55', '84'),
		);

		if (isset($rcGrids[$code])) {
			list($base, $tax, $cn) = $rcGrids[$code];
			if (!$credit) {
				$add($g, $ht + (1 - $d) * $vc);
				$add($base, $ht);
				$add($tax, $vc);
				$add('59', $d * $vc);
			} else {
				// Credit note: the tax grid cannot be lowered (n° 216, 230).
				$c = -$ht;
				$cvc = -$vc;
				$regularize = $this->regularizeRc || $d < 1;
				$add($g, -($c + ($regularize ? (1 - $d) * $cvc : 0)));
				$add($base, -$c);
				$add($cn, $c);
				if ($regularize) {
					$add('61', $d * $cvc);
					$add('62', $cvc);
				}
			}
			return $out;
		}

		switch ($code) {
			case EmtvabeClassifier::P_BE_VAT:
				if (!$credit) {
					$add($g, $ht + (1 - $d) * $vat);
					$add('59', $d * $vat);
				} else {
					$add($g, $ht + (1 - $d) * $vat); // negative amounts: deducted
					$add('85', -$ht);
					$add('63', -$d * $vat);
				}
				break;
			case EmtvabeClassifier::P_BE_NOVAT:
			case EmtvabeClassifier::P_IMPORT_CUSTOMS:
				$add($g, $ht);
				if ($credit) {
					$add('85', -$ht);
				}
				break;
			case EmtvabeClassifier::P_FOREIGN_VAT:
				$add($g, $ht + $vat); // foreign VAT is a cost, not deductible in Belgium
				if ($credit) {
					$add('85', -$ht);
				}
				break;
		}
		return $out;
	}
}
