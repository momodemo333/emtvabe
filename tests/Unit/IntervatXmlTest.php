<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 */

use PHPUnit\Framework\TestCase;

/**
 * XML files produced from data set A, validated against the official XSD
 * shipped in xsd/ (data set L of the study for the formats).
 */
class IntervatXmlTest extends TestCase
{
	/** @var array<string,string> */
	private $declarant = array('vat' => 'BE 0123.456.749', 'name' => 'Exemple SRL — Société', 'street' => 'Rue de la Loi 16', 'zip' => '1000',
		'town' => 'Bruxelles', 'country' => 'BE', 'email' => 'compta@example.be', 'phone' => '+32 2 234 56 78');

	/**
	 * @return array<int,array{fact:EmtvabeLineFact,code:string}>
	 */
	private function itemsA()
	{
		$b = new EmtvabeReturnBuilder();
		$out = array();
		foreach (DatasetA::facts() as $f) {
			if ($f->direction === EmtvabeLineFact::SALE) {
				$it = $b->item($f);
				$out[] = array('fact' => $f, 'code' => $it['code']);
			}
		}
		return $out;
	}

	public function testVatReturnDatasetAIsValid()
	{
		$r = (new EmtvabeReturnBuilder())->build(array_values(DatasetA::facts()));
		$xml = EmtvabeIntervatXml::vatReturn($this->declarant, new EmtvabePeriod('Q', 2026, 4), $r['result']['grids'], array('reference' => 'TVA-2026-Q4', 'restitution' => true));
		$this->assertSame(array(), EmtvabeXsdValidator::validate($xml, 'TVA'), $xml);
		$this->assertStringContainsString('<VATNumber>0123456749</VATNumber>', $xml);
		$this->assertStringContainsString('<ns2:Amount GridNumber="72">343.50</ns2:Amount>', $xml);
		$this->assertStringContainsString('<ns2:Amount GridNumber="1">200.00</ns2:Amount>', $xml);
		$this->assertStringContainsString('<ns2:Quarter>4</ns2:Quarter>', $xml);
		$this->assertStringContainsString('Restitution="YES"', $xml);
		$this->assertStringContainsString('<Phone>+3222345678</Phone>', $xml);
		$this->assertStringNotContainsString('GridNumber="71"', $xml);
		$this->assertDoesNotMatchRegularExpression('#<([A-Za-z0-9:]+)[^>]*/>|<([A-Za-z0-9:]+)[^>]*></\2>#', str_replace('<ns2:Ask Restitution="YES" Payment="NO"/>', '', $xml), 'no empty element');
	}

	public function testNilReturnAndFormats()
	{
		$xml = EmtvabeIntervatXml::vatReturn(array('vat' => '0123456749'), new EmtvabePeriod('M', 2026, 12), array('71' => 0.0));
		$this->assertSame(array(), EmtvabeXsdValidator::validate($xml, 'TVA'), $xml);
		$this->assertStringContainsString('<ns2:Amount GridNumber="71">0.00</ns2:Amount>', $xml);
		$this->assertStringContainsString('<ns2:Month>12</ns2:Month>', $xml);
		$this->assertStringNotContainsString('<Name', $xml);
		$this->assertSame('1234567.80', EmtvabeIntervatXml::amount(1234567.8));
		$this->assertSame('-300.00', EmtvabeIntervatXml::amount(-300, true));
		$this->assertSame('300.00', EmtvabeIntervatXml::amount(-300));
		$this->assertSame('0.00', EmtvabeIntervatXml::amount(-0.001, true));
		$this->assertSame('TVA_BE0123456749_2026Q4.xml', EmtvabeIntervatXml::fileName('TVA', 'BE 0123.456.749', '2026-Q4'));
	}

	public function testXsdRejectsWrongFiles()
	{
		$xml = EmtvabeIntervatXml::vatReturn(array('vat' => '0123456749'), new EmtvabePeriod('Q', 2026, 4), array('71' => 0.0));
		$this->assertNotSame(array(), EmtvabeXsdValidator::validate(str_replace('GridNumber="71"', 'GridNumber="91"', $xml), 'TVA'));
		$this->assertNotSame(array(), EmtvabeXsdValidator::validate(str_replace('<VATNumber>0123456749', '<VATNumber>BE0123456749', $xml), 'TVA'));
		$this->assertNotSame(array(), EmtvabeXsdValidator::validate('<oops', 'TVA'));
	}

	public function testIntraListingDatasetA()
	{
		$period = new EmtvabePeriod('Q', 2026, 4);
		$ico = EmtvabeListingBuilder::intra($this->itemsA(), $period);
		$this->assertSame(array(), $ico['errors']);
		$this->assertCount(2, $ico['lines']);
		$this->assertSame(array('DE', '123456789', 'S', 500.0), array($ico['lines'][0]['country'], $ico['lines'][0]['number'], $ico['lines'][0]['code'], $ico['lines'][0]['amount']));
		$this->assertSame(array('FR', '12345678901', 'L', 1700.0), array($ico['lines'][1]['country'], $ico['lines'][1]['number'], $ico['lines'][1]['code'], $ico['lines'][1]['amount']));
		$this->assertEqualsWithDelta(2200.0, $ico['total'], 0.001);
		$xml = EmtvabeIntervatXml::intraListing($this->declarant, $period, $ico['lines'], 'ICO-2026-Q4');
		$this->assertSame(array(), EmtvabeXsdValidator::validate($xml, 'ICO'), $xml);
		$this->assertStringContainsString('AmountSum="2200.00"', $xml);
	}

	public function testIntraListingCorrectionOfEarlierPeriod()
	{
		$period = new EmtvabePeriod('Q', 2026, 4);
		$nc = DatasetA::sale(array('countryCode' => 'GR', 'vatNumber' => 'EL123456789', 'docType' => 2, 'originDate' => '2026-08-10', 'productType' => 0, 'rate' => 0, 'totalHt' => -300));
		$ico = EmtvabeListingBuilder::intra(array(array('fact' => $nc, 'code' => 'S_IC_GOODS')), $period);
		$this->assertSame('EL', $ico['lines'][0]['country']);
		$this->assertSame('2026-Q3', $ico['lines'][0]['correcting']->key());
		$xml = EmtvabeIntervatXml::intraListing(array('vat' => '0123456749'), $period, $ico['lines']);
		$this->assertSame(array(), EmtvabeXsdValidator::validate($xml, 'ICO'), $xml);
		$this->assertStringContainsString('<ns2:CorrectingPeriod>', $xml);
		$this->assertStringContainsString('issuedBy="EL"', $xml);

		$bad = EmtvabeListingBuilder::intra(array(array('fact' => DatasetA::sale(array('countryCode' => 'FR', 'totalHt' => 10)), 'code' => 'S_IC_GOODS')), $period);
		$this->assertSame('EmtvabeAlertIcoVatNumber', $bad['errors'][0]['key']);
	}

	public function testClientListing()
	{
		$items = $this->itemsA();
		$items[] = array('fact' => DatasetA::sale(array('countryCode' => 'BE', 'socId' => 99, 'socName' => 'Sans numéro', 'productType' => 1, 'rate' => 21, 'totalHt' => 400, 'totalVat' => 84)), 'code' => 'S_BE_21');
		$items[] = array('fact' => DatasetA::sale(array('countryCode' => 'BE', 'vatNumber' => '0123456749', 'socId' => 98, 'docType' => 2, 'originDate' => '2025-12-20', 'productType' => 1, 'rate' => 21, 'totalHt' => -40, 'totalVat' => -8.4)), 'code' => 'S_BE_21');
		$lk = EmtvabeListingBuilder::clients($items, 2026);
		$byNumber = array();
		foreach ($lk['clients'] as $c) {
			$byNumber[$c['number']] = array($c['turnover'], $c['vat']);
		}
		$this->assertSame(array('0123456749' => array(-40.0, -8.4), '0202239951' => array(1500.0, 0.0), '0428759497' => array(900.0, 189.0)), $byNumber);
		$this->assertSame(99, $lk['missing'][0]['socid']);
		$xml = EmtvabeIntervatXml::clientListing($this->declarant, 2026, $lk['clients'], array('reference' => 'LK-2026'));
		$this->assertSame(array(), EmtvabeXsdValidator::validate($xml, 'LK'), $xml);
		$this->assertStringContainsString('TurnOverSum="2360.00"', $xml);
		$this->assertStringContainsString('<ns2:TurnOver>-40.00</ns2:TurnOver>', $xml);

		$nil = EmtvabeIntervatXml::clientListing(array('vat' => '0123456749'), 2026, array(), array('turnover' => 0));
		$this->assertSame(array(), EmtvabeXsdValidator::validate($nil, 'LK'), $nil);
	}

	public function testShippedSchemasAreTheOfficialOnes()
	{
		$expected = array(
			'NewTVA-in_v0_9.xsd', 'NewICO-in_v0_9.xsd', 'NewLK-in_v0_9.xsd', 'IntervatInputCommon_v0_9.xsd',
			'IntervatIsoTypes_v0_9.xsd', 'commontypes_v1.xsd', 'isotypes_v1.xsd',
		);
		foreach ($expected as $f) {
			$this->assertFileExists(EMTVABE_MODULE_DIR . '/xsd/' . $f);
		}
		$sums = file_get_contents(EMTVABE_MODULE_DIR . '/xsd/SHA256SUMS');
		foreach ($expected as $f) {
			$this->assertStringContainsString(hash_file('sha256', EMTVABE_MODULE_DIR . '/xsd/' . $f) . '  ' . $f, $sums, $f);
		}
	}
}
