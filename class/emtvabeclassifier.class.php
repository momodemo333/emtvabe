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
 * \file    class/emtvabeclassifier.class.php
 * \ingroup emtvabe
 * \brief   Gives each invoice line an operation code (Belgian VAT nature of the
 *          operation). Pure class: the decision tables are fixed, versioned and
 *          tested; users act through overrides and purchase profiles.
 */

require_once __DIR__ . '/emtvabelinefact.class.php';
require_once __DIR__ . '/emtvabevatnumber.class.php';
require_once __DIR__ . '/emtvabevatexresolver.class.php';

class EmtvabeClassifier
{
	/** Version of the rules, stored with each closed return */
	const ENGINE_VERSION = '1.1';

	// Sales
	const S_BE_06 = 'S_BE_06';
	const S_BE_12 = 'S_BE_12';
	const S_BE_21 = 'S_BE_21';
	const S_BE_ZERO = 'S_BE_ZERO';
	const S_COCONTRACTANT = 'S_COCONTRACTANT';
	const S_IC_GOODS = 'S_IC_GOODS';
	const S_IC_TRIANGULAR = 'S_IC_TRIANGULAR';
	const S_IC_SERVICES = 'S_IC_SERVICES';
	const S_EXPORT = 'S_EXPORT';
	const S_NONEU_SERVICES = 'S_NONEU_SERVICES';
	const S_EXEMPT_44 = 'S_EXEMPT_44';
	const S_FRANCHISE = 'S_FRANCHISE';
	const S_IGNORE = 'S_IGNORE';

	// Purchases
	const P_BE_VAT = 'P_BE_VAT';
	const P_BE_NOVAT = 'P_BE_NOVAT';
	const P_COCONTRACTANT = 'P_COCONTRACTANT';
	const P_IC_GOODS = 'P_IC_GOODS';
	const P_IC_SERVICES = 'P_IC_SERVICES';
	const P_NONEU_SERVICES = 'P_NONEU_SERVICES';
	const P_IMPORT_DEFERRED = 'P_IMPORT_DEFERRED';
	const P_IMPORT_CUSTOMS = 'P_IMPORT_CUSTOMS';
	const P_FOREIGN_VAT = 'P_FOREIGN_VAT';
	const P_IGNORE = 'P_IGNORE';

	const BLOCK = 'block';
	const WARN = 'warn';

	/** Belgian rates the periodic return knows (grids 01, 02, 03) */
	const SALE_RATES = array('6' => self::S_BE_06, '12' => self::S_BE_12, '21' => self::S_BE_21);

	/** @var bool Authorisation ET 14000 (import VAT deferred to the return) */
	private $et14000;

	/** @var bool The seller is under the small business franchise scheme */
	private $franchise;

	/**
	 * @param array<string,mixed> $options et14000 (bool), franchise (bool)
	 */
	public function __construct(array $options = array())
	{
		$this->et14000 = !empty($options['et14000']);
		$this->franchise = !empty($options['franchise']);
	}

	/**
	 * @return string[] Sale codes a user may force
	 */
	public static function saleCodes()
	{
		return array(self::S_BE_06, self::S_BE_12, self::S_BE_21, self::S_BE_ZERO, self::S_COCONTRACTANT, self::S_IC_GOODS,
			self::S_IC_TRIANGULAR, self::S_IC_SERVICES, self::S_EXPORT, self::S_NONEU_SERVICES, self::S_EXEMPT_44, self::S_FRANCHISE, self::S_IGNORE);
	}

	/**
	 * @return string[] Purchase codes a user may force
	 */
	public static function purchaseCodes()
	{
		return array(self::P_BE_VAT, self::P_BE_NOVAT, self::P_COCONTRACTANT, self::P_IC_GOODS, self::P_IC_SERVICES,
			self::P_NONEU_SERVICES, self::P_IMPORT_DEFERRED, self::P_IMPORT_CUSTOMS, self::P_FOREIGN_VAT, self::P_IGNORE);
	}

	/**
	 * Classify one line.
	 *
	 * @param EmtvabeLineFact $f Line
	 * @return array{code:string,trace:string,alerts:array<int,array{level:string,key:string}>}
	 *         code '' when the line cannot be classified (blocking alert).
	 */
	public function classify(EmtvabeLineFact $f)
	{
		return $f->direction === EmtvabeLineFact::PURCHASE ? $this->classifyPurchase($f) : $this->classifySale($f);
	}

	/**
	 * @param string $code  Code
	 * @param string $trace Rule applied (translation key)
	 * @param array<int,array{level:string,key:string}> $alerts Alerts
	 * @return array{code:string,trace:string,alerts:array<int,array{level:string,key:string}>}
	 */
	private static function r($code, $trace, array $alerts = array())
	{
		return array('code' => $code, 'trace' => $trace, 'alerts' => $alerts);
	}

	/**
	 * @param string $level block|warn
	 * @param string $key   Translation key
	 * @return array{level:string,key:string}
	 */
	private static function a($level, $key)
	{
		return array('level' => $level, 'key' => $key);
	}

	/**
	 * Country of the third party as VAT prefix, and EU membership.
	 *
	 * @param EmtvabeLineFact $f Line
	 * @return array{country:string,eu:bool,be:bool}
	 */
	private static function where(EmtvabeLineFact $f)
	{
		$c = EmtvabeVatNumber::prefixOfCountry($f->countryCode);
		if ($c === 'MC') {
			$c = 'FR'; // Monaco belongs to the French VAT territory
		}
		if ($c === 'GB' && strpos(EmtvabeVatNumber::clean($f->vatNumber), 'XI') === 0) {
			$c = 'XI'; // Northern Ireland: EU rules for goods
		}
		return array('country' => $c, 'eu' => $c !== '' && $c !== 'BE' && EmtvabeVatNumber::isEuPrefix($c), 'be' => $c === 'BE');
	}

	/**
	 * Intent of a line at 0 %: from the VATEX resolver when the repository
	 * resolved it, otherwise from the VAT code itself (INTRA, EXPORT…).
	 *
	 * @param EmtvabeLineFact $f Line
	 * @return string
	 */
	private static function intent(EmtvabeLineFact $f)
	{
		if ($f->vatIntent !== null) {
			return (string) $f->vatIntent;
		}
		$code = strtoupper(trim((string) $f->vatCode));
		if (isset(EmtvabeVatexResolver::CODE_INTENTS[$code])) {
			return EmtvabeVatexResolver::CODE_INTENTS[$code];
		}
		return strpos($code, 'VATEX-') === 0 ? EmtvabeVatexResolver::intentOfVatex($code) : '';
	}

	/**
	 * @param array{code:string,trace:string,alerts:array<int,array{level:string,key:string}>} $r      Result
	 * @param array<int,array{level:string,key:string}>                                       $alerts Alerts to add
	 * @return array{code:string,trace:string,alerts:array<int,array{level:string,key:string}>}
	 */
	private static function withAlerts(array $r, array $alerts)
	{
		if (!empty($alerts)) {
			$r['alerts'] = array_merge($alerts, $r['alerts']);
		}
		return $r;
	}

	/**
	 * @param float $a Rate
	 * @return string Rate key (6, 12, 21…) or '' when not a whole known number
	 */
	private static function rateKey($a)
	{
		$a = round((float) $a, 3);
		return (abs($a - round($a)) < 0.0001) ? (string) (int) round($a) : '';
	}

	/**
	 * @param EmtvabeLineFact $f Line
	 * @return array{code:string,trace:string,alerts:array<int,array{level:string,key:string}>}
	 */
	private function classifySale(EmtvabeLineFact $f)
	{
		// Checked before any override: a document-level override must never
		// re-declare a credit note or a payment used as a discount line.
		if ((int) $f->productType === 9 || (abs((float) $f->totalHt) < 0.000001 && abs((float) $f->totalVat) < 0.000001)) {
			return self::r(self::S_IGNORE, 'EmtvabeRuleEmptyLine');
		}
		if ($f->creditNoteDiscount) {
			return self::r(self::S_IGNORE, 'EmtvabeRuleCreditNoteDiscount');
		}
		$intent = self::intent($f);
		$goods = (int) $f->productType === 0;
		$w = self::where($f);
		// 1. Classification forced on the line: any rate
		if ($f->override !== '' && in_array($f->override, self::saleCodes(), true)) {
			return $this->forcedSale($f->override, 'EmtvabeRuleOverrideLine', $w);
		}
		$doc = ($f->docOverride !== '' && in_array($f->docOverride, self::saleCodes(), true)) ? $f->docOverride : '';
		if ($doc === self::S_IGNORE) {
			return self::r(self::S_IGNORE, 'EmtvabeRuleOverrideDoc');
		}

		// 2. Taxed line: the rate decides, the default of the document does not apply
		if ((float) $f->rate > 0) {
			$k = self::rateKey($f->rate);
			if (isset(self::SALE_RATES[$k])) {
				return self::r(self::SALE_RATES[$k], 'EmtvabeRuleBelgianRate', $this->franchise ? array(self::a(self::WARN, 'EmtvabeAlertFranchiseWithVat')) : array());
			}
			return self::r('', 'EmtvabeRuleUnknownRate', array(self::a(self::BLOCK, 'EmtvabeAlertUnknownSaleRate')));
		}
		$pre = array();
		// 3. Default of the document, for a line at 0 % whose VAT code does not contradict it
		if ($doc !== '') {
			if (self::docCompatible($doc, $intent)) {
				return $this->forcedSale($doc, 'EmtvabeRuleOverrideDoc', $w);
			}
			$pre[] = self::a(self::WARN, 'EmtvabeAlertDocOverrideIncompatible');
		}
		if ($intent === EmtvabeVatexResolver::I_FRANCHISE) {
			// A franchise code says nothing of the operation: a franchisee still
			// makes intra-community services, exports… The country rules decide
			// (they give the franchise for a Belgian or EU private customer).
			if (!$this->franchise) {
				$pre[] = self::a(self::WARN, 'EmtvabeAlertVatexFranchiseNotFranchise');
			}
			$intent = '';
		} elseif ($intent === EmtvabeVatexResolver::I_OTHER) {
			$pre[] = self::a(self::WARN, 'EmtvabeAlertVatexNotHandled');
		}
		return self::withAlerts($this->saleByIntent($f, $intent, $goods, $w), $pre);
	}

	/**
	 * Intents of the line VAT code a default of the document may refine.
	 */
	const DOC_COMPATIBLE = array(
		self::S_IC_GOODS => array('', EmtvabeVatexResolver::I_INTRA, EmtvabeVatexResolver::I_REVERSE),
		self::S_IC_TRIANGULAR => array('', EmtvabeVatexResolver::I_INTRA, EmtvabeVatexResolver::I_REVERSE),
		self::S_IC_SERVICES => array('', EmtvabeVatexResolver::I_INTRA, EmtvabeVatexResolver::I_REVERSE),
		self::S_EXPORT => array('', EmtvabeVatexResolver::I_EXPORT, EmtvabeVatexResolver::I_OUTSIDE),
		self::S_NONEU_SERVICES => array('', EmtvabeVatexResolver::I_EXPORT, EmtvabeVatexResolver::I_OUTSIDE),
		self::S_COCONTRACTANT => array('', EmtvabeVatexResolver::I_REVERSE),
		self::S_EXEMPT_44 => array('', EmtvabeVatexResolver::I_EXEMPT),
		self::S_FRANCHISE => array('', EmtvabeVatexResolver::I_FRANCHISE),
	);

	/**
	 * @param string $doc    Default operation of the document
	 * @param string $intent Intent of the VAT code of the line
	 * @return bool
	 */
	public static function docCompatible($doc, $intent)
	{
		$ok = isset(self::DOC_COMPATIBLE[$doc]) ? self::DOC_COMPATIBLE[$doc] : array('');
		return in_array((string) $intent, $ok, true);
	}

	/**
	 * A sale classification chosen by the user, with coherence warnings.
	 *
	 * @param string                                $code  Operation
	 * @param string                                $trace Rule (line or document)
	 * @param array{country:string,eu:bool,be:bool} $w     Country of the customer
	 * @return array{code:string,trace:string,alerts:array<int,array{level:string,key:string}>}
	 */
	private function forcedSale($code, $trace, array $w)
	{
		if ($code === self::S_FRANCHISE && !$this->franchise) {
			return self::r('', $trace, array(self::a(self::BLOCK, 'EmtvabeAlertFranchiseOverride')));
		}
		$alerts = array();
		$foreign = array(self::S_IC_GOODS, self::S_IC_TRIANGULAR, self::S_IC_SERVICES, self::S_EXPORT, self::S_NONEU_SERVICES);
		if (in_array($code, $foreign, true) && $w['be']) {
			$alerts[] = self::a(self::WARN, 'EmtvabeAlertForcedForeignOnBelgian');
		}
		if ($code === self::S_COCONTRACTANT && $w['country'] !== '' && !$w['be']) {
			$alerts[] = self::a(self::WARN, 'EmtvabeAlertForcedCocontractantForeign');
		}
		return self::r($code, $trace, $alerts);
	}

	/**
	 * Sale at 0 %, after the VAT code.
	 *
	 * @param EmtvabeLineFact                       $f      Line
	 * @param string                                $intent Intent
	 * @param bool                                  $goods  Goods line
	 * @param array{country:string,eu:bool,be:bool} $w      Country of the customer
	 * @return array{code:string,trace:string,alerts:array<int,array{level:string,key:string}>}
	 */
	private function saleByIntent(EmtvabeLineFact $f, $intent, $goods, array $w)
	{
		if ($intent === EmtvabeVatexResolver::I_INTRA) {
			return self::r($goods ? self::S_IC_GOODS : self::S_IC_SERVICES, 'EmtvabeRuleCodeIntra');
		}
		if ($intent === EmtvabeVatexResolver::I_EXPORT) {
			return self::r($goods ? self::S_EXPORT : self::S_NONEU_SERVICES, 'EmtvabeRuleCodeExport');
		}
		if ($intent === EmtvabeVatexResolver::I_REVERSE) {
			if ($w['be']) {
				return self::r(self::S_COCONTRACTANT, 'EmtvabeRuleCodeReverseBE');
			}
			if ($w['eu']) {
				return $goods
					? self::r(self::S_IC_GOODS, 'EmtvabeRuleCodeReverseEU', array(self::a(self::WARN, 'EmtvabeAlertReverseOnGoods')))
					: self::r(self::S_IC_SERVICES, 'EmtvabeRuleCodeReverseEU');
			}
			if ($w['country'] !== '') {
				return self::r($goods ? self::S_EXPORT : self::S_NONEU_SERVICES, 'EmtvabeRuleCodeReverseNonEU');
			}
		}
		if ($intent === EmtvabeVatexResolver::I_EXEMPT) {
			return self::r(self::S_EXEMPT_44, 'EmtvabeRuleCodeExempt', array(self::a(self::WARN, 'EmtvabeAlertExempt44')));
		}
		if ($w['country'] === '') {
			return self::r('', 'EmtvabeRuleNoCountry', array(self::a(self::BLOCK, 'EmtvabeAlertNoCountry')));
		}
		if ($w['eu']) {
			if (EmtvabeVatNumber::clean($f->vatNumber) === '') {
				if ($this->franchise) {
					return self::r(self::S_FRANCHISE, 'EmtvabeRuleFranchise'); // B2C: taxed in Belgium, under the franchise
				}
				return self::r('', 'EmtvabeRuleEuNoVatNumber', array(self::a(self::BLOCK, 'EmtvabeAlertEuZeroNoVatNumber')));
			}
			return self::r($goods ? self::S_IC_GOODS : self::S_IC_SERVICES, 'EmtvabeRuleEuCustomer');
		}
		if (!$w['be']) {
			return self::r($goods ? self::S_EXPORT : self::S_NONEU_SERVICES, 'EmtvabeRuleNonEuCustomer');
		}
		if ($this->franchise) {
			return self::r(self::S_FRANCHISE, 'EmtvabeRuleFranchise');
		}
		return self::r('', 'EmtvabeRuleBelgianZero', array(self::a(self::BLOCK, 'EmtvabeAlertBelgianZeroRate')));
	}

	/**
	 * @param EmtvabeLineFact $f Line
	 * @return array{code:string,trace:string,alerts:array<int,array{level:string,key:string}>}
	 */
	private function classifyPurchase(EmtvabeLineFact $f)
	{
		if ((int) $f->productType === 9 || (abs((float) $f->totalHt) < 0.000001 && abs((float) $f->totalVat) < 0.000001)) {
			return self::r(self::P_IGNORE, 'EmtvabeRuleEmptyLine');
		}
		if ($f->creditNoteDiscount) {
			return self::r(self::P_IGNORE, 'EmtvabeRuleCreditNoteDiscount');
		}
		if ($f->override !== '' && in_array($f->override, self::purchaseCodes(), true)) {
			return self::r($f->override, 'EmtvabeRuleOverrideLine');
		}
		// Default of the document: every line of a supplier invoice (as in 1.0):
		// a reverse-charged purchase often keeps its lines at 21 % in Dolibarr.
		if ($f->docOverride !== '' && in_array($f->docOverride, self::purchaseCodes(), true)) {
			return self::r($f->docOverride, 'EmtvabeRuleOverrideDoc');
		}
		if ($f->profileCode === 'EXCLUDE') {
			return self::r(self::P_IGNORE, 'EmtvabeRuleProfileExclude');
		}
		$intent = self::intent($f);
		$goods = (int) $f->productType === 0;
		$w = self::where($f);
		$rate = (float) $f->rate;

		if ($w['country'] === '') {
			return self::r('', 'EmtvabeRuleNoCountry', array(self::a(self::BLOCK, 'EmtvabeAlertNoCountry')));
		}
		if ($w['be']) {
			if ($rate > 0) {
				$alerts = array();
				if (!in_array(self::rateKey($rate), array('6', '12', '21'), true)) {
					$alerts[] = self::a(self::WARN, 'EmtvabeAlertUnusualPurchaseRate');
				}
				return self::r(self::P_BE_VAT, 'EmtvabeRuleBelgianSupplierVat', $alerts);
			}
			if ($f->reverseCharge || $intent === EmtvabeVatexResolver::I_REVERSE) {
				return self::r(self::P_COCONTRACTANT, 'EmtvabeRuleBelgianReverse');
			}
			if ($intent === EmtvabeVatexResolver::I_EXEMPT) {
				return self::r(self::P_BE_NOVAT, 'EmtvabeRuleBelgianExempt');
			}
			return self::r(self::P_BE_NOVAT, 'EmtvabeRuleBelgianNoVat', array(self::a(self::WARN, 'EmtvabeAlertBelgianPurchaseNoVat')));
		}
		if ($rate > 0) {
			if ($f->reverseCharge) {
				$alerts = array(self::a(self::WARN, 'EmtvabeAlertRateOnReverseCharge'));
				if ($w['eu']) {
					return self::r($goods ? self::P_IC_GOODS : self::P_IC_SERVICES, 'EmtvabeRuleEuSupplier', $alerts);
				}
				return self::r($goods ? ($this->et14000 ? self::P_IMPORT_DEFERRED : self::P_IMPORT_CUSTOMS) : self::P_NONEU_SERVICES, 'EmtvabeRuleNonEuServices', $alerts);
			}
			if ($f->supplierVat === 'belgian') {
				return self::r(self::P_BE_VAT, 'EmtvabeRuleForeignSupplierBelgianVat');
			}
			return self::r(self::P_FOREIGN_VAT, 'EmtvabeRuleForeignVat', $f->supplierVat === 'foreign' ? array() : array(self::a(self::WARN, 'EmtvabeAlertForeignSupplierVat')));
		}
		if ($w['eu']) {
			$alerts = EmtvabeVatNumber::clean($f->vatNumber) === '' ? array(self::a(self::WARN, 'EmtvabeAlertEuSupplierNoVatNumber')) : array();
			return self::r($goods ? self::P_IC_GOODS : self::P_IC_SERVICES, 'EmtvabeRuleEuSupplier', $alerts);
		}
		if (!$goods) {
			return self::r(self::P_NONEU_SERVICES, 'EmtvabeRuleNonEuServices');
		}
		if ($this->et14000) {
			return self::r(self::P_IMPORT_DEFERRED, 'EmtvabeRuleImportDeferred');
		}
		return self::r(self::P_IMPORT_CUSTOMS, 'EmtvabeRuleImportCustoms', array(self::a(self::WARN, 'EmtvabeAlertImportCustoms')));
	}
}
