<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 *
 * Data set A of the study: Q4 2026 return of a quarterly filer, normal regime.
 * Expected result: grid 72 = 343.50.
 */

class DatasetA
{
	/**
	 * @param array<string,mixed> $d Values
	 * @return EmtvabeLineFact
	 */
	public static function sale(array $d)
	{
		static $id = 100;
		$id++;
		return EmtvabeLineFact::fromArray($d + array(
			'direction' => EmtvabeLineFact::SALE, 'sourceType' => 'facture', 'docId' => $id, 'lineId' => $id,
			'docRef' => 'V' . $id, 'docDate' => '2026-11-15', 'socId' => $id,
		));
	}

	/**
	 * @param array<string,mixed> $d Values
	 * @return EmtvabeLineFact
	 */
	public static function purchase(array $d)
	{
		static $id = 500;
		$id++;
		return EmtvabeLineFact::fromArray($d + array(
			'direction' => EmtvabeLineFact::PURCHASE, 'sourceType' => 'facture_fourn', 'docId' => $id, 'lineId' => $id,
			'docRef' => 'A' . $id, 'docDate' => '2026-11-15', 'socId' => $id,
		));
	}

	/**
	 * @return array<string,EmtvabeLineFact>
	 */
	public static function facts()
	{
		return array(
			'V1' => self::sale(array('countryCode' => 'BE', 'vatNumber' => 'BE0428759497', 'socId' => 1, 'socName' => 'Client BE 1', 'productType' => 1, 'rate' => 21, 'totalHt' => 1000, 'totalVat' => 210)),
			'V2' => self::sale(array('countryCode' => 'BE', 'isPrivate' => true, 'socId' => 2, 'productType' => 0, 'rate' => 6, 'totalHt' => 200, 'totalVat' => 12)),
			'V3' => self::sale(array('countryCode' => 'BE', 'vatNumber' => '0417497106', 'socId' => 3, 'productType' => 1, 'rate' => 12, 'totalHt' => 100, 'totalVat' => 12)),
			'V4' => self::sale(array('countryCode' => 'FR', 'vatNumber' => 'FR12345678901', 'socId' => 4, 'productType' => 0, 'rate' => 0, 'vatCode' => 'INTRA', 'totalHt' => 2000, 'totalVat' => 0)),
			'V5' => self::sale(array('countryCode' => 'DE', 'vatNumber' => 'DE123456789', 'socId' => 5, 'productType' => 1, 'rate' => 0, 'totalHt' => 500, 'totalVat' => 0)),
			'V6' => self::sale(array('countryCode' => 'US', 'socId' => 6, 'productType' => 0, 'rate' => 0, 'vatCode' => 'EXPORT', 'totalHt' => 800, 'totalVat' => 0)),
			'V7' => self::sale(array('countryCode' => 'BE', 'vatNumber' => 'BE0202239951', 'socId' => 7, 'productType' => 1, 'rate' => 0, 'vatCode' => 'REVERSE', 'totalHt' => 1500, 'totalVat' => 0)),
			'V8' => self::sale(array('countryCode' => 'BE', 'vatNumber' => 'BE0428759497', 'socId' => 1, 'docType' => 2, 'originDate' => '2026-11-15', 'productType' => 1, 'rate' => 21, 'totalHt' => -100, 'totalVat' => -21)),
			'V9' => self::sale(array('countryCode' => 'FR', 'vatNumber' => 'FR12345678901', 'socId' => 4, 'docType' => 2, 'originDate' => '2026-11-15', 'productType' => 0, 'rate' => 0, 'vatCode' => 'INTRA', 'totalHt' => -300, 'totalVat' => 0)),
			'A1' => self::purchase(array('countryCode' => 'BE', 'productType' => 0, 'rate' => 21, 'totalHt' => 400, 'totalVat' => 84, 'profileCode' => 'GOODS')),
			'A2' => self::purchase(array('countryCode' => 'BE', 'productType' => 1, 'rate' => 21, 'totalHt' => 300, 'totalVat' => 63, 'profileCode' => 'SERVICES')),
			'A3' => self::purchase(array('countryCode' => 'BE', 'productType' => 0, 'rate' => 21, 'totalHt' => 2000, 'totalVat' => 420, 'profileCode' => 'INVEST')),
			'A4' => self::purchase(array('countryCode' => 'NL', 'vatNumber' => 'NL123456789B01', 'productType' => 0, 'rate' => 0, 'totalHt' => 1000, 'totalVat' => 0, 'profileCode' => 'GOODS')),
			'A5' => self::purchase(array('countryCode' => 'IE', 'vatNumber' => 'IE1234567T', 'productType' => 1, 'rate' => 0, 'totalHt' => 250, 'totalVat' => 0, 'profileCode' => 'SERVICES')),
			'A6' => self::purchase(array('countryCode' => 'US', 'productType' => 1, 'rate' => 0, 'totalHt' => 100, 'totalVat' => 0, 'profileCode' => 'SERVICES')),
			'A7' => self::purchase(array('countryCode' => 'BE', 'productType' => 1, 'rate' => 0, 'reverseCharge' => true, 'totalHt' => 600, 'totalVat' => 0, 'profileCode' => 'SERVICES')),
			'A8' => self::purchase(array('countryCode' => 'BE', 'docType' => 2, 'productType' => 0, 'rate' => 21, 'totalHt' => -50, 'totalVat' => -10.5, 'profileCode' => 'GOODS')),
			'A9' => self::purchase(array('countryCode' => 'BE', 'productType' => 1, 'rate' => 12, 'totalHt' => 100, 'totalVat' => 12, 'profileCode' => 'RESTAURANT')),
			'A10' => self::purchase(array('countryCode' => 'FR', 'vatNumber' => 'FR98765432101', 'supplierVat' => 'foreign', 'productType' => 1, 'rate' => 10, 'totalHt' => 200, 'totalVat' => 20, 'profileCode' => 'SERVICES')),
		);
	}

	/**
	 * @return array<string,float> Expected grids of the study (§ 10.3)
	 */
	public static function expected()
	{
		return array(
			'01' => 200.00, '02' => 100.00, '03' => 1000.00, '44' => 500.00, '45' => 1500.00, '46' => 2000.00, '47' => 800.00,
			'48' => 300.00, '49' => 100.00, '81' => 1350.00, '82' => 1582.00, '83' => 2000.00, '85' => 50.00, '86' => 1000.00,
			'87' => 700.00, '88' => 250.00, '54' => 234.00, '55' => 262.50, '56' => 147.00, '63' => 10.50, '59' => 976.50,
			'64' => 21.00, '72' => 343.50,
		);
	}
}
