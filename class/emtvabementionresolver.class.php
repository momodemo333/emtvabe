<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    class/emtvabementionresolver.class.php
 * \ingroup emtvabe
 * \brief   Which Belgian VAT mentions an invoice must carry, from the operation
 *          codes of its lines. Pure class: returns mention keys; texts live in
 *          the language files and can be replaced in the setup.
 */

require_once __DIR__ . '/emtvabeclassifier.class.php';

class EmtvabeMentionResolver
{
	const KEYS = array('COCONTRACTANT', 'IC_GOODS', 'IC_TRIANGULAR', 'IC_SERVICES', 'EXPORT', 'NONEU_SERVICES', 'EXEMPT_44', 'RENO6', 'FRANCHISE');

	const BY_CODE = array(
		EmtvabeClassifier::S_COCONTRACTANT => 'COCONTRACTANT',
		EmtvabeClassifier::S_IC_GOODS => 'IC_GOODS',
		EmtvabeClassifier::S_IC_TRIANGULAR => 'IC_TRIANGULAR',
		EmtvabeClassifier::S_IC_SERVICES => 'IC_SERVICES',
		EmtvabeClassifier::S_EXPORT => 'EXPORT',
		EmtvabeClassifier::S_NONEU_SERVICES => 'NONEU_SERVICES',
		EmtvabeClassifier::S_EXEMPT_44 => 'EXEMPT_44',
	);

	/**
	 * @param string[] $codes   Operation codes of the lines
	 * @param string   $regime  normal|franchise (regime of the seller)
	 * @param string   $choice  '' automatic, reno6 (add the 6 % renovation mention), none (no mention)
	 * @return array{keys:string[],warnings:string[]}
	 */
	public static function resolve(array $codes, $regime = 'normal', $choice = '')
	{
		if ($choice === 'none') {
			return array('keys' => array(), 'warnings' => array());
		}
		$found = array();
		if ($regime === 'franchise') {
			// Franchise: the franchise mention, plus the mentions of the
			// operations a franchisee still makes (intra-community service…).
			$found['FRANCHISE'] = true;
		}
		foreach ($codes as $c) {
			if (isset(self::BY_CODE[$c])) {
				$found[self::BY_CODE[$c]] = true;
			}
		}
		$warnings = array();
		if ($choice === 'reno6') {
			$found['RENO6'] = true;
			if (!in_array(EmtvabeClassifier::S_BE_06, $codes, true)) {
				$warnings[] = 'EmtvabeWarnReno6WithoutRate6';
			}
		}
		$keys = array();
		foreach (self::KEYS as $k) {
			if (isset($found[$k])) {
				$keys[] = $k;
			}
		}
		return array('keys' => $keys, 'warnings' => $warnings);
	}
}
