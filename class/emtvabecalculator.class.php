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
 * \file    class/emtvabecalculator.class.php
 * \ingroup emtvabe
 * \brief   Totals of a periodic VAT return: one rounding per grid, manual
 *          adjustments, carry-over of negative input grids, balance 71 / 72,
 *          consistency checks. Pure class.
 */

require_once __DIR__ . '/emtvabegridmapper.class.php';

class EmtvabeCalculator
{
	/** Grids that hold a tax amount (section IV and V) */
	const TAX_GRIDS = array('54', '55', '56', '57', '61', '63', '59', '62', '64');

	/**
	 * Compute the return.
	 *
	 * @param array<int,array{grid:string,amount:float}> $postings    Amounts per line
	 * @param array<string,float>                         $adjustments Manual adjustments per grid (signed)
	 * @param array<string,float>                         $carryIn     Deductions still to apply per carry grid (positive)
	 * @return array{grids:array<string,float>,computed:array<string,float>,carry_out:array<string,float>,
	 *               xx:float,yy:float,errors:array<int,array{key:string,grid:string,amount:float}>}
	 */
	public static function compute(array $postings, array $adjustments = array(), array $carryIn = array())
	{
		$sum = array();
		foreach ($postings as $p) {
			$g = str_pad((string) $p['grid'], 2, '0', STR_PAD_LEFT);
			$sum[$g] = ($sum[$g] ?? 0.0) + (float) $p['amount'];
		}
		$computed = array();
		foreach ($sum as $g => $v) {
			$computed[$g] = self::round2($v);
		}
		$grids = array();
		$carryOut = array();
		$errors = array();
		foreach (EmtvabeGridMapper::GRIDS as $g) {
			if ($g === '71' || $g === '72') {
				continue;
			}
			$v = ($computed[$g] ?? 0.0) + self::round2((float) ($adjustments[$g] ?? 0.0));
			if (in_array($g, EmtvabeGridMapper::CARRY_GRIDS, true)) {
				$net = self::round2($v - self::round2((float) ($carryIn[$g] ?? 0.0)));
				if ($net < 0) {
					$carryOut[$g] = -$net;
					$net = 0.0;
				}
				$v = $net;
			}
			$v = self::round2($v);
			if ($v < 0) {
				$errors[] = array('key' => 'EmtvabeErrorNegativeGrid', 'grid' => $g, 'amount' => $v);
			}
			if (abs($v) >= 0.005) {
				$grids[$g] = $v;
			}
		}
		$xx = 0.0;
		foreach (array('54', '55', '56', '57', '61', '63') as $g) {
			$xx += max(0.0, $grids[$g] ?? 0.0);
		}
		$yy = 0.0;
		foreach (array('59', '62', '64') as $g) {
			$yy += max(0.0, $grids[$g] ?? 0.0);
		}
		$xx = self::round2($xx);
		$yy = self::round2($yy);
		if ($xx >= $yy) {
			$grids['71'] = self::round2($xx - $yy);
		} else {
			$grids['72'] = self::round2($yy - $xx);
		}
		return array('grids' => self::sortGrids($grids), 'computed' => $computed, 'carry_out' => $carryOut, 'xx' => $xx, 'yy' => $yy, 'errors' => $errors);
	}

	/**
	 * Warnings Intervat may raise (to justify) on an otherwise valid return.
	 * Thresholds and codes: § 1.6 of the study; never blocking.
	 *
	 * @param array<string,float> $g Grids
	 * @return array<int,array{key:string,detail:string}>
	 */
	public static function checks(array $g)
	{
		$v = function ($k) use ($g) {
			return (float) ($g[$k] ?? 0.0);
		};
		$w = array();
		if (($v('86') + $v('88')) > 0 && $v('55') == 0.0) {
			$w[] = array('key' => 'EmtvabeCheck55', 'detail' => 'W_TVA_GRID_55');
		}
		if ($v('87') > 0 && ($v('56') + $v('57')) == 0.0) {
			$w[] = array('key' => 'EmtvabeCheck5657', 'detail' => 'W_TVA_GRID_5657');
		}
		$in = $v('81') + $v('82') + $v('83') + $v('84') + $v('85');
		if ($v('59') > round(0.21 * $in, 2) + 0.005) {
			$w[] = array('key' => 'EmtvabeCheck59', 'detail' => 'W_TVA_GRID_59');
		}
		if ($v('00') > $in + 0.005 && $v('00') > 0) {
			$w[] = array('key' => 'EmtvabeCheck00', 'detail' => 'W_TVA_GRID_00_SUM');
		}
		if ($v('44') + $v('46') + $v('48') > 0) {
			$w[] = array('key' => 'EmtvabeCheckIntraListing', 'detail' => 'W_TVA_GRID_PRESENCE_444648');
		}
		$expected54 = round(0.06 * $v('01') + 0.12 * $v('02') + 0.21 * $v('03'), 2);
		if (abs($v('54') - $expected54) > 61.97) {
			$w[] = array('key' => 'EmtvabeCheck54', 'detail' => sprintf('%.2f / %.2f', $v('54'), $expected54));
		}
		if ($v('64') > round(0.21 * $v('49'), 2) + 61.97) {
			$w[] = array('key' => 'EmtvabeCheck64', 'detail' => '');
		}
		if ($v('63') > round(0.21 * $v('85'), 2) + 61.97) {
			$w[] = array('key' => 'EmtvabeCheck63', 'detail' => '');
		}
		return $w;
	}

	/**
	 * Difference per grid of a document changed after its return was filed,
	 * turned into what the next return may carry: an output grid is never
	 * lowered (a lower base goes to 48 / 49 as a correction, n° 98, 134), a
	 * tax grid is never lowered (less tax due goes to 62, less deduction to 61,
	 * n° 216, 230). Input grids 81-88 may be negative (carried over).
	 *
	 * A credit note that vanished lowers 48 / 49: the base goes back to the
	 * output grid of the original operation; lower 84 / 85 are dropped (the
	 * input grid already carries the correction).
	 *
	 * @param array<string,float> $delta   Difference per grid (new - old)
	 * @param string              $oldCode Operation code declared before the change
	 * @return array<string,float> Adjustments per grid
	 */
	public static function regularization(array $delta, $oldCode = '')
	{
		$origin = array(
			EmtvabeClassifier::S_BE_06 => '01', EmtvabeClassifier::S_BE_12 => '02', EmtvabeClassifier::S_BE_21 => '03',
			EmtvabeClassifier::S_BE_ZERO => '00', EmtvabeClassifier::S_EXEMPT_44 => '00', EmtvabeClassifier::S_COCONTRACTANT => '45',
			EmtvabeClassifier::S_EXPORT => '47', EmtvabeClassifier::S_NONEU_SERVICES => '47', EmtvabeClassifier::S_IC_GOODS => '46',
			EmtvabeClassifier::S_IC_TRIANGULAR => '46', EmtvabeClassifier::S_IC_SERVICES => '44',
		);
		$out = array();
		$add = function ($g, $v) use (&$out) {
			$out[$g] = round(($out[$g] ?? 0.0) + $v, 2);
		};
		foreach ($delta as $g => $v) {
			$g = str_pad((string) $g, 2, '0', STR_PAD_LEFT);
			$v = (float) $v;
			if ($v >= 0 || in_array($g, EmtvabeGridMapper::CARRY_GRIDS, true)) {
				$add($g, $v);
			} elseif (in_array($g, array('84', '85'), true)) {
				continue;
			} elseif (in_array($g, array('48', '49'), true)) {
				$add($origin[$oldCode] ?? ($g === '48' ? '46' : '03'), -$v);
			} elseif (in_array($g, array('44', '46'), true)) {
				$add('48', -$v);
			} elseif (in_array($g, array('00', '01', '02', '03', '45', '47'), true)) {
				$add('49', -$v);
			} elseif (in_array($g, array('54', '55', '56', '57', '61', '63'), true)) {
				$add('62', -$v);
			} elseif (in_array($g, array('59', '62', '64'), true)) {
				$add('61', -$v);
			} else {
				$add($g, $v); // 48 / 49 lowered: left as is, the return will flag a negative grid
			}
		}
		return self::sortGrids(array_filter($out, function ($v) {
			return abs($v) >= 0.005;
		}));
	}

	/**
	 * @param float $v Value
	 * @return float Rounded to the cent (half away from zero)
	 */
	public static function round2($v)
	{
		$r = round((float) $v, 2);
		return $r == 0.0 ? 0.0 : $r;
	}

	/**
	 * @param array<string,float> $grids Grids
	 * @return array<string,float> In the order of the form
	 */
	public static function sortGrids(array $grids)
	{
		$out = array();
		foreach (EmtvabeGridMapper::GRIDS as $g) {
			if (array_key_exists($g, $grids)) {
				$out[$g] = $grids[$g];
			}
		}
		return $out;
	}
}
