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
 * \file    class/emtvabevatnumber.class.php
 * \ingroup emtvabe
 * \brief   VAT numbers: normalisation, Belgian modulo 97 check, country prefix
 *          as Intervat expects it. Pure class (no Dolibarr dependency).
 */

class EmtvabeVatNumber
{
	/**
	 * EU member states (VAT prefixes, Greece = EL, Northern Ireland = XI).
	 */
	const EU_PREFIXES = array('AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI');

	/**
	 * Country codes accepted by Intervat in the intra-community listing
	 * (MSCountryCodeExclBE of IntervatIsoTypes_v0_9.xsd).
	 */
	const INTERVAT_ICO_COUNTRIES = array('AT', 'BG', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'EL', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE', 'HR', 'XI', 'MC', 'GB', 'XU');

	/**
	 * Remove spaces, dots, dashes, slashes; upper case.
	 *
	 * @param string|null $raw Number as typed
	 * @return string
	 */
	public static function clean($raw)
	{
		return strtoupper(preg_replace('/[\s.\-\/_,]+/', '', (string) $raw));
	}

	/**
	 * ISO country code (Dolibarr) to VAT prefix (GR -> EL).
	 *
	 * @param string $iso Country code
	 * @return string
	 */
	public static function prefixOfCountry($iso)
	{
		$iso = strtoupper((string) $iso);
		return $iso === 'GR' ? 'EL' : $iso;
	}

	/**
	 * Split a VAT number into prefix and national part. The prefix comes from
	 * the number itself when present, otherwise from the country of the third
	 * party.
	 *
	 * @param string|null $raw         Number as typed
	 * @param string      $countryIso  Country of the third party (fallback)
	 * @return array{prefix:string,number:string}
	 */
	public static function split($raw, $countryIso = '')
	{
		$c = self::clean($raw);
		if ($c === '') {
			return array('prefix' => '', 'number' => '');
		}
		if (preg_match('/^([A-Z]{2})([0-9A-Z+*]+)$/', $c, $m)) {
			$prefix = $m[1] === 'GR' ? 'EL' : $m[1];
			$number = $m[2];
		} else {
			$prefix = self::prefixOfCountry($countryIso);
			$number = $c;
		}
		if ($prefix === 'BE' && preg_match('/^[0-9]{9}$/', $number)) {
			$number = '0' . $number; // old 9-digit form
		}
		return array('prefix' => $prefix, 'number' => $number);
	}

	/**
	 * Belgian number on 10 digits (without "BE"), or '' if not Belgian/invalid shape.
	 *
	 * @param string|null $raw Number as typed
	 * @return string
	 */
	public static function belgianDigits($raw)
	{
		$s = self::split($raw, 'BE');
		if ($s['prefix'] !== 'BE' || !preg_match('/^[01][0-9]{9}$/', $s['number'])) {
			return '';
		}
		return $s['number'];
	}

	/**
	 * Modulo 97 check of a Belgian enterprise / VAT number: the last two digits
	 * equal 97 - (first eight digits mod 97).
	 *
	 * @param string|null $raw Number as typed
	 * @return bool
	 */
	public static function isValidBelgian($raw)
	{
		$d = self::belgianDigits($raw);
		if ($d === '') {
			return false;
		}
		$base = (int) substr($d, 0, 8);
		$check = (int) substr($d, 8, 2);
		return (97 - ($base % 97)) === $check;
	}

	/**
	 * Does the prefix belong to an EU member state?
	 *
	 * @param string $prefix VAT prefix
	 * @return bool
	 */
	public static function isEuPrefix($prefix)
	{
		return in_array(strtoupper((string) $prefix), self::EU_PREFIXES, true);
	}
}
