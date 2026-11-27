<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 */

use PHPUnit\Framework\TestCase;

/**
 * Periodic return on the data sets of the study (§ 10.3) and the official
 * examples of the detailed notice of the SPF Finances (n° 161, 231).
 */
class ReturnBuilderTest extends TestCase
{
	/**
	 * @param array<string,float> $expected Expected
	 * @param array<string,float> $actual   Actual
	 * @return void
	 */
	private function assertGrids(array $expected, array $actual)
	{
		ksort($expected);
		ksort($actual);
		$this->assertEquals($expected, $actual, '', 0.001);
	}

	public function testDatasetAQuarter4()
	{
		$b = new EmtvabeReturnBuilder();
		$r = $b->build(array_values(DatasetA::facts()));
		$this->assertSame(array(), $r['blocking']);
		$this->assertGrids(DatasetA::expected(), $r['result']['grids']);
		$this->assertEqualsWithDelta(654.00, $r['result']['xx'], 0.001);
		$this->assertEqualsWithDelta(997.50, $r['result']['yy'], 0.001);
	}

	public function testDatasetACodes()
	{
		$b = new EmtvabeReturnBuilder();
		$codes = array();
		foreach (DatasetA::facts() as $k => $f) {
			$codes[$k] = $b->item($f)['code'];
		}
		$this->assertSame(array(
			'V1' => 'S_BE_21', 'V2' => 'S_BE_06', 'V3' => 'S_BE_12', 'V4' => 'S_IC_GOODS', 'V5' => 'S_IC_SERVICES',
			'V6' => 'S_EXPORT', 'V7' => 'S_COCONTRACTANT', 'V8' => 'S_BE_21', 'V9' => 'S_IC_GOODS',
			'A1' => 'P_BE_VAT', 'A2' => 'P_BE_VAT', 'A3' => 'P_BE_VAT', 'A4' => 'P_IC_GOODS', 'A5' => 'P_IC_SERVICES',
			'A6' => 'P_NONEU_SERVICES', 'A7' => 'P_COCONTRACTANT', 'A8' => 'P_BE_VAT', 'A9' => 'P_BE_VAT', 'A10' => 'P_FOREIGN_VAT',
		), $codes);
	}

	public function testChecksOnDatasetA()
	{
		$b = new EmtvabeReturnBuilder();
		$r = $b->build(array_values(DatasetA::facts()));
		$keys = array_column($r['checks'], 'key');
		// 44 / 46 / 48 filled: reminder of the intra-community listing; nothing else.
		$this->assertSame(array('EmtvabeCheckIntraListing'), $keys);
	}

	/** Data set B: nil return. */
	public function testNilReturn()
	{
		$r = (new EmtvabeReturnBuilder())->build(array());
		$this->assertSame(array('71' => 0.0), $r['result']['grids']);
	}

	/** Data set C: carry-over of a negative grid 81. */
	public function testCarryOverOfNegativeInputGrid()
	{
		$b = new EmtvabeReturnBuilder();
		$q1 = $b->build(array(DatasetA::purchase(array('countryCode' => 'BE', 'docType' => 2, 'productType' => 0, 'rate' => 21, 'totalHt' => -500, 'totalVat' => -105, 'profileCode' => 'GOODS'))));
		$this->assertArrayNotHasKey('81', $q1['result']['grids']);
		$this->assertEqualsWithDelta(500.0, $q1['result']['grids']['85'], 0.001);
		$this->assertEqualsWithDelta(105.0, $q1['result']['grids']['63'], 0.001);
		$this->assertEqualsWithDelta(105.0, $q1['result']['grids']['71'], 0.001);
		$this->assertSame(array('81' => 500.0), $q1['result']['carry_out']);
		$this->assertSame(array(), $q1['blocking']);

		$q2 = $b->build(array(DatasetA::purchase(array('countryCode' => 'BE', 'productType' => 0, 'rate' => 21, 'totalHt' => 800, 'totalVat' => 168, 'profileCode' => 'GOODS'))), array(), $q1['result']['carry_out']);
		$this->assertEqualsWithDelta(300.0, $q2['result']['grids']['81'], 0.001);
		$this->assertSame(array(), $q2['result']['carry_out']);
	}

	/** Data set D: credit note on an intra-community acquisition, tolerance and regularisation. */
	public function testCreditNoteOnIntraCommunityAcquisition()
	{
		$nc = array('countryCode' => 'NL', 'vatNumber' => 'NL123456789B01', 'docType' => 2, 'productType' => 0, 'rate' => 0, 'totalHt' => -250, 'totalVat' => 0, 'profileCode' => 'GOODS');
		$tolerance = (new EmtvabeReturnBuilder())->build(array(DatasetA::purchase($nc)), array(), array('81' => 0, '86' => 0));
		$g = $tolerance['result']['grids'];
		$this->assertEqualsWithDelta(250.0, $g['84'], 0.001);
		$this->assertArrayNotHasKey('61', $g);
		$this->assertArrayNotHasKey('62', $g);
		$this->assertEqualsWithDelta(250.0, $tolerance['result']['carry_out']['81'], 0.001);
		$this->assertEqualsWithDelta(250.0, $tolerance['result']['carry_out']['86'], 0.001);

		$reg = (new EmtvabeReturnBuilder(array(), array('regularize_rc' => true)))->build(array(DatasetA::purchase($nc)));
		$this->assertEqualsWithDelta(52.50, $reg['result']['grids']['61'], 0.001);
		$this->assertEqualsWithDelta(52.50, $reg['result']['grids']['62'], 0.001);
	}

	/** Data set E: official example n° 231 of the notice (deduction 70 %). */
	public function testOfficialExample231()
	{
		$profiles = array('P70' => array('grid' => '81', 'pct' => 70.0, 'rc_rate' => null));
		$b = new EmtvabeReturnBuilder($profiles);
		$jan = $b->build(array(DatasetA::purchase(array('countryCode' => 'DE', 'vatNumber' => 'DE123456789', 'productType' => 0, 'rate' => 0, 'totalHt' => 2500, 'totalVat' => 0, 'profileCode' => 'P70'))));
		$g = $jan['result']['grids'];
		$this->assertEqualsWithDelta(2657.50, $g['81'], 0.001);
		$this->assertEqualsWithDelta(2500.00, $g['86'], 0.001);
		$this->assertEqualsWithDelta(525.00, $g['55'], 0.001);
		$this->assertEqualsWithDelta(367.50, $g['59'], 0.001);

		$feb = $b->build(array(DatasetA::purchase(array('countryCode' => 'DE', 'vatNumber' => 'DE123456789', 'docType' => 2, 'productType' => 0, 'rate' => 0, 'totalHt' => -250, 'totalVat' => 0, 'profileCode' => 'P70'))));
		$g = $feb['result']['grids'];
		$this->assertEqualsWithDelta(250.00, $g['84'], 0.001);
		$this->assertEqualsWithDelta(36.75, $g['61'], 0.001);
		$this->assertEqualsWithDelta(52.50, $g['62'], 0.001);
		$this->assertEqualsWithDelta(265.75, $feb['result']['carry_out']['81'], 0.001);
	}

	/** Official example n° 161: car, deduction limited to 50 %, non-deductible VAT added to grid 83. */
	public function testOfficialExample161()
	{
		$profiles = array('CAR_BUY' => array('grid' => '83', 'pct' => 50.0, 'rc_rate' => null));
		$r = (new EmtvabeReturnBuilder($profiles))->build(array(DatasetA::purchase(array('countryCode' => 'DE', 'vatNumber' => 'DE123456789', 'productType' => 0, 'rate' => 0, 'totalHt' => 25000, 'totalVat' => 0, 'profileCode' => 'CAR_BUY'))));
		$g = $r['result']['grids'];
		$this->assertEqualsWithDelta(25000.00, $g['86'], 0.001);
		$this->assertEqualsWithDelta(5250.00, $g['55'], 0.001);
		$this->assertEqualsWithDelta(2625.00, $g['59'], 0.001);
		// The notice gives 18 550 because the private use (30 %) is excluded from the base; a 50 % profile gives 27 625.
		$this->assertEqualsWithDelta(27625.00, $g['83'], 0.001);
	}

	/** Data set H: a deposit invoice then the final invoice deducting it: no credit note grids. */
	public function testDepositDeduction()
	{
		$b = new EmtvabeReturnBuilder();
		$q4 = $b->build(array(DatasetA::sale(array('countryCode' => 'BE', 'vatNumber' => '0428759497', 'docType' => 3, 'productType' => 1, 'rate' => 21, 'totalHt' => 300, 'totalVat' => 63))));
		$this->assertEqualsWithDelta(300.0, $q4['result']['grids']['03'], 0.001);
		$this->assertEqualsWithDelta(63.0, $q4['result']['grids']['54'], 0.001);
		$q1 = $b->build(array(
			DatasetA::sale(array('countryCode' => 'BE', 'vatNumber' => '0428759497', 'productType' => 1, 'rate' => 21, 'totalHt' => 1000, 'totalVat' => 210)),
			DatasetA::sale(array('countryCode' => 'BE', 'vatNumber' => '0428759497', 'productType' => 1, 'rate' => 21, 'totalHt' => -300, 'totalVat' => -63, 'depositDeduction' => true)),
		));
		$g = $q1['result']['grids'];
		$this->assertEqualsWithDelta(700.0, $g['03'], 0.001);
		$this->assertEqualsWithDelta(147.0, $g['54'], 0.001);
		$this->assertArrayNotHasKey('49', $g);
		$this->assertArrayNotHasKey('64', $g);
	}

	/** A credit note used as a discount line is ignored (already declared with the credit note). */
	public function testCreditNoteDiscountLineIgnored()
	{
		$it = (new EmtvabeReturnBuilder())->item(DatasetA::sale(array('countryCode' => 'BE', 'productType' => 1, 'rate' => 21, 'totalHt' => -50, 'totalVat' => -10.5, 'creditNoteDiscount' => true)));
		$this->assertSame('S_IGNORE', $it['code']);
		$this->assertSame(array(), $it['postings']);
	}

	/** Data set J: lines that cannot be classified block the XML. */
	public function testBlockingLines()
	{
		$r = (new EmtvabeReturnBuilder())->build(array(
			DatasetA::sale(array('countryCode' => 'BE', 'vatNumber' => '0428759497', 'productType' => 1, 'rate' => 0, 'totalHt' => 100)),
			DatasetA::sale(array('countryCode' => 'FR', 'productType' => 0, 'rate' => 0, 'totalHt' => 100)),
			DatasetA::sale(array('countryCode' => 'BE', 'productType' => 0, 'rate' => 20, 'totalHt' => 100, 'totalVat' => 20)),
			DatasetA::purchase(array('countryCode' => '', 'productType' => 0, 'rate' => 21, 'totalHt' => 100, 'totalVat' => 21)),
		));
		$this->assertSame(array('EmtvabeAlertBelgianZeroRate', 'EmtvabeAlertEuZeroNoVatNumber', 'EmtvabeAlertUnknownSaleRate', 'EmtvabeAlertNoCountry'), array_column($r['blocking'], 'key'));
	}

	/** A discount line inside an ordinary invoice nets the grid instead of going to 49. */
	public function testDiscountLineNets()
	{
		$r = (new EmtvabeReturnBuilder())->build(array(
			DatasetA::sale(array('countryCode' => 'BE', 'productType' => 0, 'rate' => 21, 'totalHt' => 1000, 'totalVat' => 210)),
			DatasetA::sale(array('countryCode' => 'BE', 'productType' => 0, 'rate' => 21, 'totalHt' => -100, 'totalVat' => -21)),
		));
		$this->assertEqualsWithDelta(900.0, $r['result']['grids']['03'], 0.001);
		$this->assertEqualsWithDelta(189.0, $r['result']['grids']['54'], 0.001);
		$this->assertArrayNotHasKey('49', $r['result']['grids']);
	}

	/** Manual adjustments are added to the computed grids; negative output grid is an error. */
	public function testAdjustments()
	{
		$r = (new EmtvabeReturnBuilder())->build(
			array(DatasetA::sale(array('countryCode' => 'BE', 'productType' => 0, 'rate' => 21, 'totalHt' => 1000, 'totalVat' => 210))),
			array('59' => 40.0, '61' => 2.5)
		);
		$this->assertEqualsWithDelta(40.0, $r['result']['grids']['59'], 0.001);
		$this->assertEqualsWithDelta(172.5, $r['result']['grids']['71'], 0.001);

		$bad = (new EmtvabeReturnBuilder())->build(array(), array('03' => -10.0));
		$this->assertSame('EmtvabeErrorNegativeGrid', $bad['blocking'][0]['key']);
	}

	/** Import of goods: customs by default (warning), deferred with ET 14000. */
	public function testImports()
	{
		$f = array('countryCode' => 'CN', 'productType' => 0, 'rate' => 0, 'totalHt' => 1000, 'totalVat' => 0);
		$customs = (new EmtvabeReturnBuilder())->build(array(DatasetA::purchase($f)));
		$this->assertSame('P_IMPORT_CUSTOMS', $customs['items'][0]['code']);
		$this->assertSame('EmtvabeAlertImportCustoms', $customs['warnings'][0]['key']);
		$this->assertEqualsWithDelta(1000.0, $customs['result']['grids']['81'], 0.001);

		$deferred = (new EmtvabeReturnBuilder(array(), array('et14000' => true)))->build(array(DatasetA::purchase($f)));
		$g = $deferred['result']['grids'];
		$this->assertEqualsWithDelta(1000.0, $g['87'], 0.001);
		$this->assertEqualsWithDelta(210.0, $g['57'], 0.001);
		$this->assertEqualsWithDelta(210.0, $g['59'], 0.001);
		$this->assertEqualsWithDelta(0.0, $g['71'], 0.001);
	}

	/** Reverse-charge rate: line override, then product rate, then 21 %. */
	public function testReverseChargeRate()
	{
		$r = (new EmtvabeReturnBuilder())->build(array(
			DatasetA::purchase(array('countryCode' => 'NL', 'vatNumber' => 'NL1', 'productType' => 0, 'rate' => 0, 'totalHt' => 100, 'rcRateOverride' => 6.0)),
			DatasetA::purchase(array('countryCode' => 'NL', 'vatNumber' => 'NL1', 'productType' => 0, 'rate' => 0, 'totalHt' => 100, 'productRate' => 12.0)),
			DatasetA::purchase(array('countryCode' => 'NL', 'vatNumber' => 'NL1', 'productType' => 0, 'rate' => 0, 'totalHt' => 100)),
		));
		$this->assertEqualsWithDelta(39.0, $r['result']['grids']['55'], 0.001);
	}

	/** Excluded profile and foreign supplier charging Belgian VAT. */
	public function testProfilesAndSupplierSettings()
	{
		$b = new EmtvabeReturnBuilder();
		$this->assertSame('P_IGNORE', $b->item(DatasetA::purchase(array('countryCode' => 'BE', 'rate' => 21, 'totalHt' => 100, 'totalVat' => 21, 'profileCode' => 'EXCLUDE')))['code']);
		$this->assertSame('P_BE_VAT', $b->item(DatasetA::purchase(array('countryCode' => 'IE', 'rate' => 21, 'totalHt' => 100, 'totalVat' => 21, 'supplierVat' => 'belgian')))['code']);
		$it = $b->item(DatasetA::purchase(array('countryCode' => 'IE', 'rate' => 21, 'totalHt' => 100, 'totalVat' => 21)));
		$this->assertSame('P_FOREIGN_VAT', $it['code']);
		$this->assertSame('EmtvabeAlertForeignSupplierVat', $it['alerts'][0]['key']);
		$this->assertSame('P_COCONTRACTANT', $b->item(DatasetA::purchase(array('countryCode' => 'BE', 'rate' => 0, 'vatCode' => 'REVERSE', 'totalHt' => 100)))['code']);
		$this->assertSame('S_IC_TRIANGULAR', $b->item(DatasetA::sale(array('countryCode' => 'BE', 'rate' => 0, 'override' => 'S_IC_TRIANGULAR', 'totalHt' => 100)))['code']);
		$this->assertSame('S_EXPORT', $b->item(DatasetA::sale(array('countryCode' => 'BE', 'rate' => 0, 'override' => 'P_BE_VAT', 'vatCode' => 'EXPORT', 'totalHt' => 100)))['code'], 'a purchase code cannot be forced on a sale');
	}

	/** Greek customer: country GR in Dolibarr, EL for VAT. */
	public function testGreekCustomerIsEu()
	{
		$it = (new EmtvabeReturnBuilder())->item(DatasetA::sale(array('countryCode' => 'GR', 'vatNumber' => 'EL123456789', 'productType' => 0, 'rate' => 0, 'totalHt' => 100)));
		$this->assertSame('S_IC_GOODS', $it['code']);
	}
}
