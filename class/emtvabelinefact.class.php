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
 * \file    class/emtvabelinefact.class.php
 * \ingroup emtvabe
 * \brief   One line of a customer or supplier invoice and its context, as the
 *          pure rules need it. Filled by EmtvabeFactRepository from the
 *          database, or by hand in the unit tests.
 */

class EmtvabeLineFact
{
	const SALE = 'sale';
	const PURCHASE = 'purchase';

	/** @var string sale|purchase */
	public $direction = self::SALE;

	/** @var string facture|facture_fourn */
	public $sourceType = 'facture';

	/** @var int Document id */
	public $docId = 0;

	/** @var int Line id */
	public $lineId = 0;

	/** @var string Document reference */
	public $docRef = '';

	/** @var string Document date Y-m-d */
	public $docDate = '';

	/** @var int Dolibarr invoice type: 0 standard, 1 replacement, 2 credit note, 3 deposit, 5 situation */
	public $docType = 0;

	/** @var string Date of the invoice a credit note corrects (Y-m-d), '' if unknown */
	public $originDate = '';

	/** @var int Third party id */
	public $socId = 0;

	/** @var string Third party name */
	public $socName = '';

	/** @var string Country ISO code of the third party ('' if unknown) */
	public $countryCode = '';

	/** @var string VAT number as typed on the third party */
	public $vatNumber = '';

	/** @var bool Third party is a private person (typent TE_PRIVATE) */
	public $isPrivate = false;

	/** @var int 0 goods, 1 service, 9 title / subtotal */
	public $productType = 0;

	/** @var float VAT rate of the line (percent) */
	public $rate = 0.0;

	/** @var string VAT code of the line (vat_src_code: INTRA, EXPORT, REVERSE, EXEMPT…) */
	public $vatCode = '';

	/** @var string VATEX code resolved for the line ('' none) */
	public $vatex = '';

	/** @var string VAT category (UNCL 5305) resolved for the line */
	public $vatCategory = '';

	/** @var string Where the VATEX code comes from (core, company, empeppol, module, code) */
	public $vatexSource = '';

	/** @var string|null Intent given by EmtvabeVatexResolver; null: not resolved, the classifier reads vatCode */
	public $vatIntent = null;

	/** @var float Line total excluding VAT, signed as stored */
	public $totalHt = 0.0;

	/** @var float Line VAT, signed as stored */
	public $totalVat = 0.0;

	/** @var bool Reverse charge flag of the supplier invoice (vat_reverse_charge) */
	public $reverseCharge = false;

	/** @var string Operation code forced on the line or the document ('' = automatic) */
	public $override = '';

	/** @var string Default operation of the document: applies only to lines at 0 % without override (and to every line for S_IGNORE / P_IGNORE) */
	public $docOverride = '';

	/** @var bool docOverride comes from the invoice a credit note corrects */
	public $docOverrideInherited = false;

	/** @var string Purchase profile code resolved (line > product > supplier > default) */
	public $profileCode = '';

	/** @var float|null Reverse-charge rate forced on the line */
	public $rcRateOverride = null;

	/** @var float|null Default VAT rate of the product of the line */
	public $productRate = null;

	/** @var string Supplier setting for foreign suppliers charging VAT: '' unknown, foreign, belgian */
	public $supplierVat = '';

	/** @var bool Negative line deducting a deposit invoice (nets the original grid) */
	public $depositDeduction = false;

	/** @var bool Negative line using a credit note or an excess payment as a discount (already declared, or a payment) */
	public $creditNoteDiscount = false;

	/** @var bool Line dated in a closed period and added to the first open one */
	public $late = false;

	/**
	 * Is the document a credit note?
	 *
	 * @return bool
	 */
	public function isCreditNote()
	{
		return (int) $this->docType === 2;
	}

	/**
	 * Fingerprint of what the declaration depends on, to detect a document
	 * changed after its period was closed.
	 *
	 * @param string $code Operation code retained
	 * @return string
	 */
	public function hash($code)
	{
		return md5(implode('|', array(
			$this->docDate, (int) $this->docType, sprintf('%.4f', $this->totalHt), sprintf('%.4f', $this->totalVat),
			sprintf('%.3f', $this->rate), $this->vatCode, $code, $this->profileCode,
			$this->rcRateOverride === null ? '' : sprintf('%.3f', $this->rcRateOverride),
		)));
	}

	/**
	 * Build from an associative array (tests, repository).
	 *
	 * @param array<string,mixed> $data Values
	 * @return EmtvabeLineFact
	 */
	public static function fromArray(array $data)
	{
		$f = new self();
		foreach ($data as $k => $v) {
			if (property_exists($f, $k)) {
				$f->$k = $v;
			}
		}
		return $f;
	}
}
