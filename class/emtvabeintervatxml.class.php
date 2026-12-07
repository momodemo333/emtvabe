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
 * \file    class/emtvabeintervatxml.class.php
 * \ingroup emtvabe
 * \brief   Writes the Intervat XML files (periodic VAT return, intra-community
 *          listing, annual client listing) following the official schemas
 *          NewTVA-in_v0_9, NewICO-in_v0_9 and NewLK-in_v0_9 of the SPF
 *          Finances. Pure class; empty optional elements are never written
 *          (Intervat rejects empty tags).
 */

require_once __DIR__ . '/emtvabevatnumber.class.php';
require_once __DIR__ . '/emtvabeperiod.class.php';

class EmtvabeIntervatXml
{
	const NS_COMMON = 'http://www.minfin.fgov.be/InputCommon';
	const NS_VAT = 'http://www.minfin.fgov.be/VATConsignment';
	const NS_ICO = 'http://www.minfin.fgov.be/IntraConsignment';
	const NS_LK = 'http://www.minfin.fgov.be/ClientListingConsignment';

	/**
	 * Amount in the Intervat format: dot, two decimals.
	 *
	 * @param float $v      Amount
	 * @param bool  $signed Allow a minus sign
	 * @return string
	 */
	public static function amount($v, $signed = false)
	{
		$v = round((float) $v, 2);
		if (!$signed) {
			$v = abs($v);
		}
		if ($v == 0.0) {
			$v = 0.0;
		}
		return number_format($v, 2, '.', '');
	}

	/**
	 * Text cut to a maximum length, without control characters.
	 *
	 * @param string $s   Text
	 * @param int    $max Length
	 * @return string
	 */
	private static function txt($s, $max)
	{
		$s = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $s));
		return function_exists('mb_substr') ? mb_substr($s, 0, $max, 'UTF-8') : substr($s, 0, $max);
	}

	/**
	 * @param XMLWriter           $w         Writer
	 * @param string              $prefix    Prefix of the consignment namespace
	 * @param array<string,mixed> $declarant vat, name, street, zip, town, country, email, phone
	 * @return void
	 */
	private static function writeDeclarant(XMLWriter $w, $prefix, array $declarant)
	{
		$w->startElement($prefix . ':Declarant');
		$w->writeElement('VATNumber', EmtvabeVatNumber::belgianDigits($declarant['vat'] ?? ''));
		$fields = array(
			'Name' => array($declarant['name'] ?? '', 200),
			'Street' => array($declarant['street'] ?? '', 200),
			'PostCode' => array($declarant['zip'] ?? '', 15),
			'City' => array($declarant['town'] ?? '', 184),
			'CountryCode' => array($declarant['country'] ?? '', 2),
		);
		foreach ($fields as $tag => $def) {
			$v = self::txt($def[0], $def[1]);
			if ($v !== '') {
				$w->writeElement($tag, $v);
			}
		}
		$email = trim((string) ($declarant['email'] ?? ''));
		if ($email !== '' && preg_match('/^[^@\s]+@[^.\s]+\..+$/', $email)) {
			$w->writeElement('EmailAddress', self::txt($email, 254));
		}
		$phone = preg_replace('/[^0-9+]/', '', (string) ($declarant['phone'] ?? ''));
		if ($phone !== '' && preg_match('/^\+?[0-9]{1,20}$/', $phone)) {
			$w->writeElement('Phone', $phone);
		}
		$w->endElement();
	}

	/**
	 * @param XMLWriter     $w      Writer
	 * @param string        $prefix Prefix
	 * @param string        $tag    Element name
	 * @param EmtvabePeriod $p      Period
	 * @return void
	 */
	private static function writePeriod(XMLWriter $w, $prefix, $tag, EmtvabePeriod $p)
	{
		$w->startElement($prefix . ':' . $tag);
		$w->writeElement($prefix . ':' . ($p->type === EmtvabePeriod::MONTH ? 'Month' : 'Quarter'), (string) $p->num);
		$w->writeElement($prefix . ':Year', (string) $p->year);
		$w->endElement();
	}

	/**
	 * @param string $root      Root element (with prefix)
	 * @param string $ns        Namespace of the consignment
	 * @param string $countAttr Count attribute
	 * @return XMLWriter
	 */
	private static function open($root, $ns, $countAttr)
	{
		$w = new XMLWriter();
		$w->openMemory();
		$w->setIndent(true);
		$w->setIndentString('  ');
		$w->startDocument('1.0', 'UTF-8');
		$w->startElement($root);
		$w->writeAttribute('xmlns', self::NS_COMMON);
		$w->writeAttribute('xmlns:ns2', $ns);
		$w->writeAttribute($countAttr, '1');
		return $w;
	}

	/**
	 * Periodic VAT return.
	 *
	 * @param array<string,mixed> $declarant Declarant data
	 * @param EmtvabePeriod       $period    Period
	 * @param array<string,float> $grids     Grids (71 or 72 present)
	 * @param array<string,mixed> $options   reference (<=14 chars), restitution (bool), client_listing_nihil (bool), replaced (Intervat ref)
	 * @return string XML
	 */
	public static function vatReturn(array $declarant, EmtvabePeriod $period, array $grids, array $options = array())
	{
		$w = self::open('ns2:VATConsignment', self::NS_VAT, 'VATDeclarationsNbr');
		$w->startElement('ns2:VATDeclaration');
		$w->writeAttribute('SequenceNumber', '1');
		$ref = self::txt(preg_replace('/[^A-Za-z0-9\-_]/', '', (string) ($options['reference'] ?? '')), 14);
		if ($ref !== '') {
			$w->writeAttribute('DeclarantReference', $ref);
		}
		if (!empty($options['replaced']) && preg_match('/^[0-9]+-[0-9]{10}-[0-9]{6}$/', (string) $options['replaced'])) {
			$w->writeElement('ns2:ReplacedVATDeclaration', (string) $options['replaced']);
		}
		self::writeDeclarant($w, 'ns2', $declarant);
		self::writePeriod($w, 'ns2', 'Period', $period);
		$w->startElement('ns2:Data');
		$hasBalance = false;
		foreach ($grids as $g => $v) {
			// Numeric keys such as '72' become integers in PHP arrays.
			$g = str_pad((string) $g, 2, '0', STR_PAD_LEFT);
			$isBalance = ($g === '71' || $g === '72');
			if (!$isBalance && abs((float) $v) < 0.005) {
				continue;
			}
			if ($isBalance) {
				$hasBalance = true;
			}
			$w->startElement('ns2:Amount');
			$w->writeAttribute('GridNumber', (string) (int) $g);
			$w->text(self::amount($v));
			$w->endElement();
		}
		if (!$hasBalance) {
			$w->startElement('ns2:Amount');
			$w->writeAttribute('GridNumber', '71');
			$w->text('0.00');
			$w->endElement();
		}
		$w->endElement(); // Data
		$w->writeElement('ns2:ClientListingNihil', !empty($options['client_listing_nihil']) ? 'YES' : 'NO');
		$w->startElement('ns2:Ask');
		$w->writeAttribute('Restitution', !empty($options['restitution']) ? 'YES' : 'NO');
		$w->writeAttribute('Payment', 'NO');
		$w->endElement();
		$w->endElement(); // VATDeclaration
		$w->endElement(); // VATConsignment
		$w->endDocument();
		return $w->outputMemory();
	}

	/**
	 * Intra-community listing.
	 *
	 * @param array<string,mixed> $declarant Declarant
	 * @param EmtvabePeriod       $period    Period
	 * @param array<int,array{country:string,number:string,code:string,amount:float,correcting:EmtvabePeriod|null}> $lines Lines
	 * @param string              $reference Declarant reference
	 * @return string XML
	 */
	public static function intraListing(array $declarant, EmtvabePeriod $period, array $lines, $reference = '')
	{
		$w = self::open('ns2:IntraConsignment', self::NS_ICO, 'IntraListingsNbr');
		$sum = 0.0;
		foreach ($lines as $l) {
			$sum += round((float) $l['amount'], 2);
		}
		$w->startElement('ns2:IntraListing');
		$w->writeAttribute('SequenceNumber', '1');
		$w->writeAttribute('ClientsNbr', (string) count($lines));
		$ref = self::txt(preg_replace('/[^A-Za-z0-9\-_]/', '', (string) $reference), 14);
		if ($ref !== '') {
			$w->writeAttribute('DeclarantReference', $ref);
		}
		$w->writeAttribute('AmountSum', self::amount($sum, true));
		self::writeDeclarant($w, 'ns2', $declarant);
		self::writePeriod($w, 'ns2', 'Period', $period);
		$i = 0;
		foreach ($lines as $l) {
			$w->startElement('ns2:IntraClient');
			$w->writeAttribute('SequenceNumber', (string) (++$i));
			$w->startElement('ns2:CompanyVATNumber');
			$w->writeAttribute('issuedBy', (string) $l['country']);
			$w->text((string) $l['number']);
			$w->endElement();
			$w->writeElement('ns2:Code', (string) $l['code']);
			$w->writeElement('ns2:Amount', self::amount($l['amount'], true));
			if (!empty($l['correcting']) && $l['correcting'] instanceof EmtvabePeriod) {
				self::writePeriod($w, 'ns2', 'CorrectingPeriod', $l['correcting']);
			}
			$w->endElement();
		}
		$w->endElement();
		$w->endElement();
		$w->endDocument();
		return $w->outputMemory();
	}

	/**
	 * Annual client listing.
	 *
	 * @param array<string,mixed> $declarant Declarant
	 * @param int                 $year      Year
	 * @param array<int,array{number:string,turnover:float,vat:float}> $clients Clients (Belgian numbers, 10 digits)
	 * @param array<string,mixed> $options   reference, turnover (franchise: total turnover), replaced
	 * @return string XML
	 */
	public static function clientListing(array $declarant, $year, array $clients, array $options = array())
	{
		$w = self::open('ns2:ClientListingConsignment', self::NS_LK, 'ClientListingsNbr');
		$sumT = 0.0;
		$sumV = 0.0;
		foreach ($clients as $c) {
			$sumT += round((float) $c['turnover'], 2);
			$sumV += round((float) $c['vat'], 2);
		}
		$w->startElement('ns2:ClientListing');
		$w->writeAttribute('SequenceNumber', '1');
		$w->writeAttribute('ClientsNbr', (string) count($clients));
		$ref = self::txt(preg_replace('/[^A-Za-z0-9\-_]/', '', (string) ($options['reference'] ?? '')), 14);
		if ($ref !== '') {
			$w->writeAttribute('DeclarantReference', $ref);
		}
		$w->writeAttribute('TurnOverSum', self::amount($sumT, true));
		$w->writeAttribute('VATAmountSum', self::amount($sumV, true));
		if (!empty($options['replaced']) && preg_match('/^[0-9]+-[0-9]{10}-[0-9]{6}$/', (string) $options['replaced'])) {
			$w->writeElement('ns2:ReplacedClientListing', (string) $options['replaced']);
		}
		self::writeDeclarant($w, 'ns2', $declarant);
		$w->writeElement('ns2:Period', (string) (int) $year);
		if (array_key_exists('turnover', $options) && $options['turnover'] !== null) {
			$w->writeElement('ns2:TurnOver', self::amount($options['turnover'], true));
		}
		$i = 0;
		foreach ($clients as $c) {
			$w->startElement('ns2:Client');
			$w->writeAttribute('SequenceNumber', (string) (++$i));
			$w->startElement('ns2:CompanyVATNumber');
			$w->writeAttribute('issuedBy', 'BE');
			$w->text((string) $c['number']);
			$w->endElement();
			$w->writeElement('ns2:TurnOver', self::amount($c['turnover'], true));
			$w->writeElement('ns2:VATAmount', self::amount($c['vat'], true));
			$w->endElement();
		}
		$w->endElement();
		$w->endElement();
		$w->endDocument();
		return $w->outputMemory();
	}

	/**
	 * File name without accents or special characters, e.g. TVA_BE0123456749_2026Q4.xml
	 *
	 * @param string $kind      TVA, ICO or LK
	 * @param string $vat       Declarant VAT number
	 * @param string $periodKey Period key or year
	 * @return string
	 */
	public static function fileName($kind, $vat, $periodKey)
	{
		return preg_replace('/[^A-Za-z0-9_.\-]/', '', $kind . '_BE' . EmtvabeVatNumber::belgianDigits($vat) . '_' . str_replace('-', '', (string) $periodKey) . '.xml');
	}
}
