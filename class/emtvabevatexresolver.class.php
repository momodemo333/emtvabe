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
 * \file    class/emtvabevatexresolver.class.php
 * \ingroup emtvabe
 * \brief   Gives an invoice line its VAT exemption code (VATEX, CEF list used
 *          by EN 16931 / Peppol), its VAT category (UNCL 5305) and the intent
 *          the classifier works with. Pure class: the rows of the VAT rate
 *          dictionary and the settings are given by the caller
 *          (EmtvabeVatexSource reads them from the database).
 *
 * Order of the sources for a line at 0 %:
 *   1. core   column llx_c_tva.einvoice_vatex (Dolibarr 24 and later);
 *   2. company constant MAIN_INFO_SOCIETE_VAT_EXEMPTION_CODE, for a plain 0 %
 *              line (no VAT code) of a seller under the franchise scheme;
 *   3. empeppol table llx_empeppol_vatex_map, when emPeppol is installed;
 *   4. module  own correspondence of emtvabe (VAT code => VATEX), editable;
 *   5. code    the VAT code of the line is itself a VATEX code.
 */

class EmtvabeVatexResolver
{
	const SRC_CORE = 'core';
	const SRC_COMPANY = 'company';
	const SRC_EMPEPPOL = 'empeppol';
	const SRC_MODULE = 'module';
	const SRC_CODE = 'code';

	// Intents: what the classifier needs to know about a line at 0 %
	const I_INTRA = 'INTRA';
	const I_EXPORT = 'EXPORT';
	const I_REVERSE = 'REVERSE';
	const I_EXEMPT = 'EXEMPT';
	const I_FRANCHISE = 'FRANCHISE';
	const I_OUTSIDE = 'OUTSIDE';
	const I_OTHER = 'OTHER';

	/** Correspondence shipped with emtvabe (codes of emtvabe and emPeppol) */
	const DEFAULT_MAP = array(
		'INTRA' => 'VATEX-EU-IC',
		'EXPORT' => 'VATEX-EU-G',
		'REVERSE' => 'VATEX-EU-AE',
		'EXEMPT' => 'VATEX-EU-132',
	);

	/**
	 * VATEX code list (CEF) as published by OpenPeppol for Peppol BIS Billing
	 * 3.0 (https://docs.peppol.eu/poacc/billing/3.0/codelist/vatex/, read on
	 * 2026-11-28). Used to warn on a code typed by hand, never to refuse it.
	 */
	const KNOWN_CODES = array(
		'VATEX-EU-132', 'VATEX-EU-132-1A', 'VATEX-EU-132-1B', 'VATEX-EU-132-1C', 'VATEX-EU-132-1D',
		'VATEX-EU-132-1E', 'VATEX-EU-132-1F', 'VATEX-EU-132-1G', 'VATEX-EU-132-1H', 'VATEX-EU-132-1I',
		'VATEX-EU-132-1J', 'VATEX-EU-132-1K', 'VATEX-EU-132-1L', 'VATEX-EU-132-1M', 'VATEX-EU-132-1N',
		'VATEX-EU-132-1O', 'VATEX-EU-132-1P', 'VATEX-EU-132-1Q', 'VATEX-EU-135-1', 'VATEX-EU-143',
		'VATEX-EU-143-1A', 'VATEX-EU-143-1B', 'VATEX-EU-143-1C', 'VATEX-EU-143-1D', 'VATEX-EU-143-1E',
		'VATEX-EU-143-1F', 'VATEX-EU-143-1FA', 'VATEX-EU-143-1G', 'VATEX-EU-143-1H', 'VATEX-EU-143-1I',
		'VATEX-EU-143-1J', 'VATEX-EU-143-1K', 'VATEX-EU-143-1L', 'VATEX-EU-144', 'VATEX-EU-146-1E', 'VATEX-EU-148',
		'VATEX-EU-148-A', 'VATEX-EU-148-B', 'VATEX-EU-148-C', 'VATEX-EU-148-D', 'VATEX-EU-148-E', 'VATEX-EU-148-F',
		'VATEX-EU-148-G', 'VATEX-EU-151', 'VATEX-EU-151-1A', 'VATEX-EU-151-1AA', 'VATEX-EU-151-1B',
		'VATEX-EU-151-1C', 'VATEX-EU-151-1D', 'VATEX-EU-151-1E', 'VATEX-EU-153', 'VATEX-EU-159', 'VATEX-EU-309',
		'VATEX-EU-79-C', 'VATEX-EU-AE', 'VATEX-EU-D', 'VATEX-EU-F', 'VATEX-EU-G', 'VATEX-EU-I', 'VATEX-EU-IC',
		'VATEX-EU-J', 'VATEX-EU-O', 'VATEX-FR-298SEXDECIESA', 'VATEX-FR-AE', 'VATEX-FR-CGI261-1',
		'VATEX-FR-CGI261-2', 'VATEX-FR-CGI261-3', 'VATEX-FR-CGI261-4', 'VATEX-FR-CGI261-5', 'VATEX-FR-CGI261-7',
		'VATEX-FR-CGI261-8', 'VATEX-FR-CGI261A', 'VATEX-FR-CGI261B', 'VATEX-FR-CGI261C-1', 'VATEX-FR-CGI261C-2',
		'VATEX-FR-CGI261C-3', 'VATEX-FR-CGI261D-1', 'VATEX-FR-CGI261D-1BIS', 'VATEX-FR-CGI261D-2',
		'VATEX-FR-CGI261D-3', 'VATEX-FR-CGI261D-4', 'VATEX-FR-CGI261E-1', 'VATEX-FR-CGI261E-2', 'VATEX-FR-CGI275',
		'VATEX-FR-CGI277A', 'VATEX-FR-CGI295', 'VATEX-FR-CNWVAT', 'VATEX-FR-FRANCHISE',
	);

	/** VAT codes of emtvabe that are an intent by themselves (before VATEX) */
	const CODE_INTENTS = array('INTRA' => self::I_INTRA, 'EXPORT' => self::I_EXPORT, 'REVERSE' => self::I_REVERSE, 'EXEMPT' => self::I_EXEMPT);

	/** @var array<string,array{core:string,empeppol:string,empeppol_category:string}> Rows by key rate|CODE */
	private $rows = array();

	/** @var array<string,string> VAT code => VATEX */
	private $moduleMap;

	/** @var string */
	private $companyCode;

	/** @var bool */
	private $franchise;

	/**
	 * @param array<int,array<string,mixed>> $rows        Rows of llx_c_tva for the seller country:
	 *                                                    rate, code, core (einvoice_vatex or null when the column
	 *                                                    does not exist), empeppol, empeppol_category
	 * @param array<string,string>           $moduleMap   VAT code => VATEX (emtvabe correspondence)
	 * @param string                         $companyCode MAIN_INFO_SOCIETE_VAT_EXEMPTION_CODE
	 * @param bool                           $franchise   Seller under the franchise scheme
	 */
	public function __construct(array $rows = array(), array $moduleMap = self::DEFAULT_MAP, $companyCode = '', $franchise = false)
	{
		foreach ($rows as $r) {
			$k = self::key(isset($r['rate']) ? $r['rate'] : 0, isset($r['code']) ? $r['code'] : '');
			$this->rows[$k] = array(
				'core' => self::clean(isset($r['core']) ? $r['core'] : ''),
				'empeppol' => self::clean(isset($r['empeppol']) ? $r['empeppol'] : ''),
				'empeppol_category' => strtoupper(trim((string) (isset($r['empeppol_category']) ? $r['empeppol_category'] : ''))),
			);
		}
		$this->moduleMap = array();
		foreach ($moduleMap as $code => $vatex) {
			$code = strtoupper(trim((string) $code));
			$vatex = self::clean($vatex);
			if ($code !== '' && $vatex !== '') {
				$this->moduleMap[$code] = $vatex;
			}
		}
		$this->companyCode = self::clean($companyCode);
		$this->franchise = (bool) $franchise;
	}

	/**
	 * @param mixed $v Value
	 * @return string VATEX code in upper case, '' when empty
	 */
	public static function clean($v)
	{
		return strtoupper(trim((string) $v));
	}

	/**
	 * @param float|string $rate Rate
	 * @param string       $code VAT code (vat_src_code)
	 * @return string
	 */
	public static function key($rate, $code)
	{
		return sprintf('%.3f', round((float) $rate, 3)) . '|' . strtoupper(trim((string) $code));
	}

	/**
	 * @param string $vatex Code
	 * @return bool The code is in the published VATEX list
	 */
	public static function isKnownCode($vatex)
	{
		return in_array(self::clean($vatex), self::KNOWN_CODES, true);
	}

	/**
	 * @param string $vatex Code
	 * @return bool The value looks like a VATEX code (VATEX-XX-…)
	 */
	public static function isValidCode($vatex)
	{
		return (bool) preg_match('/^VATEX-[A-Z]{2}(-[A-Z0-9]+)+$/', self::clean($vatex)) && strlen((string) $vatex) <= 32;
	}

	/**
	 * Resolve one line.
	 *
	 * @param float|string $rate    Rate of the line
	 * @param string       $vatCode VAT code of the line (vat_src_code)
	 * @return array{vatex:string,category:string,intent:string,source:string}
	 */
	public function resolve($rate, $vatCode)
	{
		$code = strtoupper(trim((string) $vatCode));
		if ((float) $rate > 0) {
			return array('vatex' => '', 'category' => 'S', 'intent' => '', 'source' => '');
		}
		$row = isset($this->rows[self::key(0, $code)]) ? $this->rows[self::key(0, $code)] : null;
		$vatex = '';
		$source = '';
		$category = '';
		if ($row !== null && $row['core'] !== '') {
			$vatex = $row['core'];
			$source = self::SRC_CORE;
		} elseif ($code === '' && $this->franchise && $this->companyCode !== '') {
			$vatex = $this->companyCode;
			$source = self::SRC_COMPANY;
		} elseif ($row !== null && $row['empeppol'] !== '') {
			$vatex = $row['empeppol'];
			$source = self::SRC_EMPEPPOL;
			$category = $row['empeppol_category'];
		} elseif ($code !== '' && isset($this->moduleMap[$code])) {
			$vatex = $this->moduleMap[$code];
			$source = self::SRC_MODULE;
		} elseif (strpos($code, 'VATEX-') === 0) {
			$vatex = $code;
			$source = self::SRC_CODE;
		}
		if ($source === self::SRC_COMPANY) {
			$intent = ''; // detail of the franchise only, never an operation
		} elseif ($vatex !== '') {
			$intent = self::intentOfVatex($vatex);
		} else {
			$intent = isset(self::CODE_INTENTS[$code]) ? self::CODE_INTENTS[$code] : '';
		}
		if ($category === '') {
			$category = $vatex !== '' ? self::categoryOfVatex($vatex) : ($intent !== '' ? self::categoryOfIntent($intent) : 'Z');
		}
		return array('vatex' => $vatex, 'category' => $category, 'intent' => $intent, 'source' => $source);
	}

	/**
	 * What a VATEX code means for the Belgian return.
	 *
	 * @param string $vatex Code
	 * @return string Intent; I_OTHER for a code emtvabe does not interpret
	 */
	public static function intentOfVatex($vatex)
	{
		$v = self::clean($vatex);
		if ($v === '') {
			return '';
		}
		if ($v === 'VATEX-EU-IC') {
			return self::I_INTRA;
		}
		if ($v === 'VATEX-EU-G') {
			return self::I_EXPORT;
		}
		if ($v === 'VATEX-EU-AE') {
			return self::I_REVERSE;
		}
		if ($v === 'VATEX-EU-O') {
			return self::I_OUTSIDE;
		}
		if (strpos($v, 'FRANCHISE') !== false) {
			return self::I_FRANCHISE;
		}
		// Articles 132 and 135 of the directive: art. 44 of the Belgian VAT Code
		if (preg_match('/^VATEX-EU-13[25]([^0-9]|$)/', $v)) {
			return self::I_EXEMPT;
		}
		return self::I_OTHER;
	}

	/**
	 * @param string $vatex Code
	 * @return string VAT category (UNCL 5305)
	 */
	public static function categoryOfVatex($vatex)
	{
		$v = self::clean($vatex);
		$map = array('VATEX-EU-IC' => 'K', 'VATEX-EU-G' => 'G', 'VATEX-EU-AE' => 'AE', 'VATEX-EU-O' => 'O');
		return isset($map[$v]) ? $map[$v] : 'E';
	}

	/**
	 * @param string $intent Intent
	 * @return string VAT category (UNCL 5305)
	 */
	public static function categoryOfIntent($intent)
	{
		$map = array(self::I_INTRA => 'K', self::I_EXPORT => 'G', self::I_REVERSE => 'AE', self::I_OUTSIDE => 'O');
		return isset($map[$intent]) ? $map[$intent] : 'E';
	}

	/**
	 * VAT category and VATEX code of a sale line, from its final operation
	 * (classifier result): what an e-invoice should carry. The VAT code of the
	 * line only adds detail where the operation leaves a choice (exemption).
	 *
	 * @param string $operation Operation code (EmtvabeClassifier::S_…)
	 * @param string $lineVatex VATEX resolved from the VAT code of the line
	 * @return array{category:string,vatex:string,conflict:bool} conflict: the
	 *         line VATEX says something else than the operation
	 */
	public static function forOperation($operation, $lineVatex = '')
	{
		$lineVatex = self::clean($lineVatex);
		$fixed = array(
			'S_COCONTRACTANT' => array('AE', 'VATEX-EU-AE'),
			'S_IC_GOODS' => array('K', 'VATEX-EU-IC'),
			'S_IC_TRIANGULAR' => array('K', 'VATEX-EU-IC'),
			// Service to an EU business: reverse charged by the customer
			'S_IC_SERVICES' => array('AE', 'VATEX-EU-AE'),
			'S_EXPORT' => array('G', 'VATEX-EU-G'),
		);
		if (isset($fixed[$operation])) {
			$conflict = $lineVatex !== '' && $lineVatex !== $fixed[$operation][1]
				// INTRA on a service line: the operation (44) is right, no conflict
				&& !($operation === 'S_IC_SERVICES' && $lineVatex === 'VATEX-EU-IC');
			return array('category' => $fixed[$operation][0], 'vatex' => $fixed[$operation][1], 'conflict' => $conflict);
		}
		switch ($operation) {
			case 'S_BE_06':
			case 'S_BE_12':
			case 'S_BE_21':
				return array('category' => 'S', 'vatex' => '', 'conflict' => false);
			case 'S_BE_ZERO':
				return array('category' => 'Z', 'vatex' => '', 'conflict' => false);
			case 'S_EXEMPT_44':
				$ok = self::intentOfVatex($lineVatex) === self::I_EXEMPT;
				return array('category' => 'E', 'vatex' => $ok ? $lineVatex : 'VATEX-EU-132', 'conflict' => $lineVatex !== '' && !$ok);
			case 'S_NONEU_SERVICES':
				// Not taxable in Belgium: Belgian tolerance, category E with the mention as reason
				return array('category' => 'E', 'vatex' => '', 'conflict' => false);
			case 'S_FRANCHISE':
				// No Belgian VATEX code exists: category E with the franchise mention;
				// the exemption code of the company, when entered, is kept
				return array('category' => 'E', 'vatex' => self::intentOfVatex($lineVatex) === self::I_FRANCHISE ? $lineVatex : '', 'conflict' => false);
		}
		return array('category' => '', 'vatex' => '', 'conflict' => false);
	}

	/**
	 * Proposals to fill the core column llx_c_tva.einvoice_vatex (Dolibarr 24+):
	 * rows at 0 % with a VAT code, an empty column and a value known from
	 * emPeppol or from the emtvabe correspondence. Rows already filled are
	 * never changed; a different value is reported as a conflict.
	 *
	 * @param array<int,array<string,mixed>> $rows      Rows (with rowid, rate, code, core, empeppol)
	 * @param array<string,string>           $moduleMap VAT code => VATEX
	 * @return array{fill:array<int,array{rowid:int,code:string,vatex:string,source:string}>,conflicts:array<int,array{rowid:int,code:string,core:string,proposed:string}>}
	 */
	public static function fillProposals(array $rows, array $moduleMap)
	{
		$map = array();
		foreach ($moduleMap as $c => $v) {
			if (self::clean($v) !== '') {
				$map[strtoupper(trim((string) $c))] = self::clean($v);
			}
		}
		$fill = array();
		$conflicts = array();
		foreach ($rows as $r) {
			$code = strtoupper(trim((string) (isset($r['code']) ? $r['code'] : '')));
			if ((float) (isset($r['rate']) ? $r['rate'] : 0) > 0 || $code === '' || !array_key_exists('core', $r) || $r['core'] === null) {
				continue;
			}
			$proposed = self::clean(isset($r['empeppol']) ? $r['empeppol'] : '');
			$source = self::SRC_EMPEPPOL;
			if ($proposed === '' && isset($map[$code])) {
				$proposed = $map[$code];
				$source = self::SRC_MODULE;
			}
			if ($proposed === '' || !self::isValidCode($proposed)) {
				continue;
			}
			$core = self::clean($r['core']);
			if ($core === '') {
				$fill[] = array('rowid' => (int) $r['rowid'], 'code' => $code, 'vatex' => $proposed, 'source' => $source);
			} elseif ($core !== $proposed) {
				$conflicts[] = array('rowid' => (int) $r['rowid'], 'code' => $code, 'core' => $core, 'proposed' => $proposed);
			}
		}
		return array('fill' => $fill, 'conflicts' => $conflicts);
	}
}
