<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 */

use PHPUnit\Framework\TestCase;

/**
 * Cases found by the independent code review of 1.0.0.
 */
class ReviewFixesTest extends TestCase
{
	/** B1: a supplier credit note used as a discount on the next invoice is declared once. */
	public function testSupplierCreditNoteUsedAsDiscountIsIgnored()
	{
		$r = (new EmtvabeReturnBuilder())->build(array(
			DatasetA::purchase(array('countryCode' => 'BE', 'docType' => 2, 'productType' => 1, 'rate' => 21, 'totalHt' => -100, 'totalVat' => -21)),
			DatasetA::purchase(array('countryCode' => 'BE', 'productType' => 1, 'rate' => 21, 'totalHt' => 1000, 'totalVat' => 210)),
			DatasetA::purchase(array('countryCode' => 'BE', 'productType' => 1, 'rate' => 21, 'totalHt' => -100, 'totalVat' => -21, 'creditNoteDiscount' => true)),
		));
		$g = $r['result']['grids'];
		$this->assertEqualsWithDelta(900.0, $g['82'], 0.001);
		$this->assertEqualsWithDelta(210.0, $g['59'], 0.001);
		$this->assertEqualsWithDelta(21.0, $g['63'], 0.001);
		$this->assertEqualsWithDelta(100.0, $g['85'], 0.001);
	}

	/** B2: franchise, Belgian sales at 0 % are classified, listed and counted in the turnover. */
	public function testFranchiseSales()
	{
		$b = new EmtvabeReturnBuilder(array(), array('franchise' => true));
		$items = array();
		foreach (array(400, 300) as $amount) {
			$f = DatasetA::sale(array('countryCode' => 'BE', 'vatNumber' => 'BE0428759497', 'socId' => 1, 'productType' => 1, 'rate' => 0, 'totalHt' => $amount));
			$it = $b->item($f);
			$this->assertSame('S_FRANCHISE', $it['code']);
			$this->assertSame(array(), $it['postings']);
			$items[] = array('fact' => $f, 'code' => $it['code']);
		}
		$f = DatasetA::sale(array('countryCode' => 'DE', 'vatNumber' => 'DE1', 'productType' => 1, 'rate' => 0, 'totalHt' => 50));
		$items[] = array('fact' => $f, 'code' => $b->item($f)['code']);
		$lk = EmtvabeListingBuilder::clients($items, 2026);
		$this->assertCount(1, $lk['clients']);
		$this->assertEqualsWithDelta(700.0, $lk['clients'][0]['turnover'], 0.001);
		$this->assertEqualsWithDelta(700.0, EmtvabeListingBuilder::belgianTurnover($items), 0.001, 'intra-community service not in the Belgian turnover');
		$this->assertSame(array('IC_SERVICES', 'FRANCHISE'), EmtvabeMentionResolver::resolve(array('S_IC_SERVICES'), 'franchise')['keys']);
		$warn = $b->item(DatasetA::sale(array('countryCode' => 'BE', 'productType' => 1, 'rate' => 21, 'totalHt' => 100, 'totalVat' => 21)));
		$this->assertSame('EmtvabeAlertFranchiseWithVat', $warn['alerts'][0]['key']);
	}

	/** I1: a document override never applies to a credit note used as a discount. */
	public function testOverrideDoesNotReachCreditNoteDiscount()
	{
		$b = new EmtvabeReturnBuilder();
		$r = $b->build(array(
			DatasetA::sale(array('countryCode' => 'FR', 'vatNumber' => 'FR1', 'productType' => 0, 'rate' => 0, 'totalHt' => 1000, 'override' => 'S_IC_TRIANGULAR')),
			DatasetA::sale(array('countryCode' => 'FR', 'vatNumber' => 'FR1', 'productType' => 0, 'rate' => 0, 'totalHt' => -100, 'override' => 'S_IC_TRIANGULAR', 'creditNoteDiscount' => true)),
		));
		$this->assertEqualsWithDelta(1000.0, $r['result']['grids']['46'], 0.001);
	}

	/** M2: Monaco is in the French VAT territory; Northern Ireland (XI) follows EU rules for goods. */
	public function testMonacoAndNorthernIreland()
	{
		$b = new EmtvabeReturnBuilder();
		$this->assertSame('S_IC_GOODS', $b->item(DatasetA::sale(array('countryCode' => 'MC', 'vatNumber' => 'FR12345678901', 'productType' => 0, 'rate' => 0, 'totalHt' => 100)))['code']);
		$this->assertSame('S_IC_GOODS', $b->item(DatasetA::sale(array('countryCode' => 'GB', 'vatNumber' => 'XI123456789', 'productType' => 0, 'rate' => 0, 'totalHt' => 100)))['code']);
		$this->assertSame('S_EXPORT', $b->item(DatasetA::sale(array('countryCode' => 'GB', 'vatNumber' => 'GB123456789', 'productType' => 0, 'rate' => 0, 'totalHt' => 100)))['code']);
	}

	/** M6: reverse-charge flag wins over a rate typed on a foreign supplier invoice. */
	public function testReverseChargeFlagWithRate()
	{
		$it = (new EmtvabeReturnBuilder())->item(DatasetA::purchase(array('countryCode' => 'NL', 'vatNumber' => 'NL1', 'reverseCharge' => true, 'productType' => 1, 'rate' => 21, 'totalHt' => 100, 'totalVat' => 21)));
		$this->assertSame('P_IC_SERVICES', $it['code']);
		$this->assertSame('EmtvabeAlertRateOnReverseCharge', $it['alerts'][0]['key']);
	}

	/** I4: correction lines of changes after closing are merged into the intra-community listing. */
	public function testIntraListingCorrections()
	{
		$p = new EmtvabePeriod('Q', 2026, 4);
		$ico = EmtvabeListingBuilder::intra(array(), $p, array(
			array('country' => 'FR', 'number' => '12345678901', 'code' => 'L', 'amount' => -2000.0, 'correcting' => new EmtvabePeriod('Q', 2026, 3)),
			array('country' => 'FR', 'number' => '12345678901', 'code' => 'L', 'amount' => 1800.0, 'correcting' => new EmtvabePeriod('Q', 2026, 3)),
		));
		$this->assertCount(1, $ico['lines']);
		$this->assertEqualsWithDelta(-200.0, $ico['lines'][0]['amount'], 0.001);
		$xml = EmtvabeIntervatXml::intraListing(array('vat' => '0123456749'), $p, $ico['lines']);
		$this->assertSame(array(), EmtvabeXsdValidator::validate($xml, 'ICO'), $xml);
	}

	/** I2: a replacement return carries the reference of the return it replaces. */
	public function testReplacementReturn()
	{
		$xml = EmtvabeIntervatXml::vatReturn(array('vat' => '0123456749'), new EmtvabePeriod('Q', 2026, 3), array('71' => 10.0), array('replaced' => '123-0123456749-000001'));
		$this->assertStringContainsString('<ns2:ReplacedVATDeclaration>123-0123456749-000001</ns2:ReplacedVATDeclaration>', $xml);
		$this->assertSame(array(), EmtvabeXsdValidator::validate($xml, 'TVA'), $xml);
	}

	/** Differences after closing never lower an output or tax grid. */
	public function testRegularizationOfChanges()
	{
		$this->assertSame(
			array('49' => 100.0, '82' => -100.0, '87' => -100.0, '61' => 21.0, '62' => 42.0),
			EmtvabeCalculator::regularization(array('03' => -100.0, '82' => -100.0, '87' => -100.0, '56' => -21.0, '54' => -21.0, '59' => -21.0))
		);
		$this->assertSame(array('46' => 50.0, '48' => 20.0), EmtvabeCalculator::regularization(array('46' => 50.0, '44' => -20.0)));
	}

	/** N3: a credit note that vanished after closing puts the base back in the original grid. */
	public function testVanishedCreditNote()
	{
		$this->assertSame(array('03' => 100.0, '61' => 21.0), EmtvabeCalculator::regularization(array('49' => -100.0, '64' => -21.0), 'S_BE_21'));
		$this->assertSame(array('46' => 300.0), EmtvabeCalculator::regularization(array('48' => -300.0), 'S_IC_GOODS'));
		$this->assertSame(array('82' => 100.0, '62' => 21.0), EmtvabeCalculator::regularization(array('82' => 100.0, '85' => -100.0, '63' => -21.0), 'P_BE_VAT'));
	}

	/** N4, N5: franchise code only under the franchise; B2C EU sales of a franchisee. */
	public function testFranchiseCodeAndB2c()
	{
		$normal = (new EmtvabeReturnBuilder())->item(DatasetA::sale(array('countryCode' => 'BE', 'rate' => 0, 'override' => 'S_FRANCHISE', 'totalHt' => 100)));
		$this->assertSame('', $normal['code']);
		$this->assertSame('EmtvabeAlertFranchiseOverride', $normal['alerts'][0]['key']);
		$fr = (new EmtvabeReturnBuilder(array(), array('franchise' => true)))->item(DatasetA::sale(array('countryCode' => 'FR', 'rate' => 0, 'productType' => 1, 'totalHt' => 100)));
		$this->assertSame('S_FRANCHISE', $fr['code']);
	}

	/** N6: rate typed on a reverse-charged line is used for the reverse-charged VAT. */
	public function testRateOnReverseChargedLine()
	{
		$r = (new EmtvabeReturnBuilder())->build(array(DatasetA::purchase(array('countryCode' => 'NL', 'vatNumber' => 'NL1', 'reverseCharge' => true, 'productType' => 0, 'rate' => 6, 'totalHt' => 100, 'totalVat' => 6))));
		$this->assertEqualsWithDelta(6.0, $r['result']['grids']['55'], 0.001);
	}
}
