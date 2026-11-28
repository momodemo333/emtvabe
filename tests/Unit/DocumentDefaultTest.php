<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 *
 * 1.1.0: default classification of the document + override per line; VAT
 * category and VATEX from the final operation; mentions grouped by reason.
 * Cases from emtvabe-vatex-mentions-brainstorm.md, § 4.3 and § 10.4.
 */

use PHPUnit\Framework\TestCase;

class DocumentDefaultTest extends TestCase
{
	private static function de(array $d)
	{
		return DatasetA::sale($d + array('countryCode' => 'DE', 'vatNumber' => 'DE123456789', 'rate' => 0, 'totalHt' => 100, 'totalVat' => 0, 'productType' => 0));
	}

	private static function be(array $d)
	{
		return DatasetA::sale($d + array('countryCode' => 'BE', 'vatNumber' => 'BE0428759497', 'rate' => 0, 'totalHt' => 100, 'totalVat' => 0, 'productType' => 1));
	}

	public function testDocumentDefaultNeverReachesTaxedLines()
	{
		$b = new EmtvabeReturnBuilder();
		// Case 1 regression: default S_IC_GOODS on the invoice, line at 21 %
		$it = $b->item(self::be(array('rate' => 21, 'totalVat' => 21, 'docOverride' => 'S_IC_GOODS')));
		$this->assertSame('S_BE_21', $it['code']);
		$this->assertSame(array('03', '54'), array_map(function ($p) {
			return str_pad((string) $p['grid'], 2, '0', STR_PAD_LEFT);
		}, $it['postings']));
		// S_IGNORE takes the whole invoice out
		$this->assertSame('S_IGNORE', $b->item(self::be(array('rate' => 21, 'totalVat' => 21, 'docOverride' => 'S_IGNORE')))['code']);
		// A line override applies whatever the rate
		$this->assertSame('S_EXPORT', $b->item(self::be(array('rate' => 21, 'totalVat' => 21, 'override' => 'S_EXPORT', 'docOverride' => 'S_IC_GOODS')))['code']);
	}

	public function testShippingFollowsTheGoodsWithADocumentDefault()
	{
		$b = new EmtvabeReturnBuilder();
		// Case 2: goods + shipping (a service) at 0 %, default "intra-community supply of goods"
		$goods = $b->item(self::de(array('docOverride' => 'S_IC_GOODS', 'productType' => 0, 'vatCode' => 'INTRA')));
		$ship = $b->item(self::de(array('docOverride' => 'S_IC_GOODS', 'productType' => 1)));
		$this->assertSame(array('S_IC_GOODS', 'S_IC_GOODS'), array($goods['code'], $ship['code']));
		$this->assertSame('46', str_pad((string) $ship['postings'][0]['grid'], 2, '0', STR_PAD_LEFT));
		$this->assertSame('EmtvabeRuleOverrideDoc', $ship['trace']);
		$this->assertSame(array(), $goods['alerts']);
		// Case 3: no default: goods 46, services 44
		$this->assertSame('S_IC_SERVICES', $b->item(self::de(array('productType' => 1)))['code']);
	}

	public function testIncompatibleLineCodeKeepsItsIntent()
	{
		$b = new EmtvabeReturnBuilder();
		$it = $b->item(self::be(array('vatCode' => 'EXEMPT', 'docOverride' => 'S_IC_GOODS')));
		$this->assertSame('S_EXEMPT_44', $it['code']);
		$this->assertContains('EmtvabeAlertDocOverrideIncompatible', array_column($it['alerts'], 'key'));
		// REVERSE is compatible with an intra-community default
		$this->assertSame('S_IC_SERVICES', $b->item(self::de(array('productType' => 1, 'vatCode' => 'REVERSE', 'docOverride' => 'S_IC_SERVICES')))['code']);
		$this->assertTrue(EmtvabeClassifier::docCompatible('S_COCONTRACTANT', 'REVERSE'));
		$this->assertFalse(EmtvabeClassifier::docCompatible('S_COCONTRACTANT', 'INTRA'));
		$this->assertTrue(EmtvabeClassifier::docCompatible('S_BE_ZERO', ''));
		$this->assertFalse(EmtvabeClassifier::docCompatible('S_BE_ZERO', 'EXEMPT'));
	}

	public function testCase1MixedInvoice()
	{
		$b = new EmtvabeReturnBuilder();
		$this->assertSame('S_BE_21', $b->item(self::be(array('rate' => 21, 'totalVat' => 21)))['code']);
		$this->assertSame('S_EXEMPT_44', $b->item(self::be(array('vatCode' => 'EXEMPT')))['code']);
		$this->assertSame('', $b->item(self::be(array()))['code']); // 0 % without reason: blocking
	}

	public function testCoherenceWarningsOfForcedClassifications()
	{
		$b = new EmtvabeReturnBuilder();
		$this->assertContains('EmtvabeAlertForcedForeignOnBelgian', array_column($b->item(self::be(array('override' => 'S_IC_SERVICES')))['alerts'], 'key'));
		$this->assertContains('EmtvabeAlertForcedCocontractantForeign', array_column($b->item(self::de(array('override' => 'S_COCONTRACTANT')))['alerts'], 'key'));
	}

	public function testPurchaseDocumentDefault()
	{
		$b = new EmtvabeReturnBuilder();
		$p = function ($d) {
			return DatasetA::purchase($d + array('countryCode' => 'NL', 'vatNumber' => 'NL123456789B01', 'rate' => 0, 'totalHt' => 100, 'totalVat' => 0, 'productType' => 1));
		};
		// Purchases keep the 1.0 scope: the default applies to every line,
		// a reverse-charged invoice keeps its lines at 21 % in Dolibarr (review 3, R2)
		$this->assertSame('P_IC_SERVICES', $b->item($p(array('rate' => 21, 'totalVat' => 21, 'docOverride' => 'P_IC_SERVICES', 'supplierVat' => 'foreign')))['code']);
		$rc = $b->item($p(array('countryCode' => 'BE', 'vatNumber' => 'BE0428759497', 'rate' => 21, 'totalHt' => 1000, 'totalVat' => 210, 'reverseCharge' => true, 'docOverride' => 'P_COCONTRACTANT')));
		$this->assertSame('P_COCONTRACTANT', $rc['code']);
		$grids = array();
		foreach ($rc['postings'] as $g) {
			$grids[str_pad((string) $g['grid'], 2, '0', STR_PAD_LEFT)] = $g['amount'];
		}
		$this->assertArrayHasKey('56', $grids);
		$this->assertArrayHasKey('87', $grids);
		$this->assertSame('P_IC_GOODS', $b->item($p(array('docOverride' => 'P_IC_GOODS')))['code']);
		$this->assertSame('P_IGNORE', $b->item($p(array('rate' => 21, 'totalVat' => 21, 'docOverride' => 'P_IGNORE')))['code']);
	}

	public function testCategoryAndVatexFromTheOperation()
	{
		$expected = array(
			'S_BE_21' => array('S', ''), 'S_BE_ZERO' => array('Z', ''), 'S_COCONTRACTANT' => array('AE', 'VATEX-EU-AE'),
			'S_IC_GOODS' => array('K', 'VATEX-EU-IC'), 'S_IC_TRIANGULAR' => array('K', 'VATEX-EU-IC'), 'S_IC_SERVICES' => array('AE', 'VATEX-EU-AE'),
			'S_EXPORT' => array('G', 'VATEX-EU-G'), 'S_NONEU_SERVICES' => array('E', ''), 'S_EXEMPT_44' => array('E', 'VATEX-EU-132'), 'S_FRANCHISE' => array('E', ''),
		);
		foreach ($expected as $op => $e) {
			$r = EmtvabeVatexResolver::forOperation($op);
			$this->assertSame($e, array($r['category'], $r['vatex']), $op);
		}
		// Precise exemption from the rate of the line
		$this->assertSame('VATEX-EU-135-1', EmtvabeVatexResolver::forOperation('S_EXEMPT_44', 'VATEX-EU-135-1')['vatex']);
		// Service coded INTRA: grid 44, AE (not K), no conflict
		$b = new EmtvabeReturnBuilder();
		$it = $b->item(self::de(array('productType' => 1, 'vatCode' => 'INTRA', 'vatex' => 'VATEX-EU-IC')));
		$this->assertSame(array('S_IC_SERVICES', 'AE', 'VATEX-EU-AE'), array($it['code'], $it['category'], $it['vatex']));
		$this->assertNotContains('EmtvabeAlertVatexOverridden', array_column($it['alerts'], 'key'));
		// Export forced on a line coded INTRA: G and a warning
		$it = $b->item(self::de(array('vatCode' => 'INTRA', 'vatex' => 'VATEX-EU-IC', 'override' => 'S_EXPORT')));
		$this->assertSame(array('G', 'VATEX-EU-G'), array($it['category'], $it['vatex']));
		$this->assertContains('EmtvabeAlertVatexOverridden', array_column($it['alerts'], 'key'));
		// Franchise without company code: E, no VATEX; with one, kept
		$f = (new EmtvabeReturnBuilder(array(), array('franchise' => true)))->item(self::be(array('countryCode' => 'BE', 'vatNumber' => '')));
		$this->assertSame(array('S_FRANCHISE', 'E', ''), array($f['code'], $f['category'], $f['vatex']));
		$this->assertSame('VATEX-FR-FRANCHISE', EmtvabeVatexResolver::forOperation('S_FRANCHISE', 'VATEX-FR-FRANCHISE')['vatex']);
		// Purchases: no e-invoice category
		$this->assertSame('', $b->item(DatasetA::purchase(array('countryCode' => 'BE', 'vatNumber' => 'BE0428759497', 'rate' => 21, 'totalHt' => 100, 'totalVat' => 21, 'productType' => 1)))['category']);
	}

	public function testMentionsGroupedWithBase()
	{
		// One reason: unchanged output (no number)
		$g = EmtvabeMentionResolver::groups(array(array('code' => 'S_IC_GOODS', 'base' => 4000), array('code' => 'S_IC_GOODS', 'base' => 800)));
		$this->assertSame(array('IC_GOODS'), $g['keys']);
		$this->assertFalse($g['numbered']);
		// Two reasons: numbered, with the base of each
		$g = EmtvabeMentionResolver::groups(array(
			array('code' => 'S_IC_GOODS', 'base' => 4000), array('code' => 'S_IC_SERVICES', 'base' => 600), array('code' => 'S_IC_GOODS', 'base' => 800), array('code' => 'S_BE_21', 'base' => 50),
		));
		$this->assertSame(array('IC_GOODS', 'IC_SERVICES'), $g['keys']);
		$this->assertTrue($g['numbered']);
		$this->assertSame(array('IC_GOODS' => 4800.0, 'IC_SERVICES' => 600.0), $g['bases']);
		// Case 6: renovation 6 % attached to the 6 % lines
		$g = EmtvabeMentionResolver::groups(array(array('code' => 'S_BE_06', 'base' => 1000), array('code' => 'S_BE_21', 'base' => 200)), 'normal', 'reno6');
		$this->assertSame(array('RENO6'), $g['keys']);
		$this->assertSame(array('RENO6' => 1000.0), $g['bases']);
		$this->assertFalse($g['numbered']);
		$g = EmtvabeMentionResolver::groups(array(array('code' => 'S_BE_21', 'base' => 200)), 'normal', 'reno6');
		$this->assertContains('EmtvabeWarnReno6WithoutRate6', $g['warnings']);
		// Franchise is never numbered
		$g = EmtvabeMentionResolver::groups(array(array('code' => 'S_FRANCHISE', 'base' => 100), array('code' => 'S_IC_SERVICES', 'base' => 50)), 'franchise');
		$this->assertSame(array('IC_SERVICES', 'FRANCHISE'), $g['keys']);
		$this->assertFalse($g['numbered']);
		// none: nothing
		$this->assertSame(array(), EmtvabeMentionResolver::groups(array(array('code' => 'S_IC_GOODS', 'base' => 1)), 'normal', 'none')['keys']);
		// A service outside the EU (E, no code) and an art. 44 exemption: two E reasons (R6)
		$g = EmtvabeMentionResolver::groups(array(
			array('code' => 'S_NONEU_SERVICES', 'base' => 10, 'category' => 'E', 'vatex' => ''),
			array('code' => 'S_EXEMPT_44', 'base' => 10, 'category' => 'E', 'vatex' => 'VATEX-EU-132'),
		));
		$this->assertContains('EmtvabeWarnMixedExemptReasons', $g['warnings']);
		// Two exemption reasons in category E
		$g = EmtvabeMentionResolver::groups(array(
			array('code' => 'S_EXEMPT_44', 'base' => 10, 'category' => 'E', 'vatex' => 'VATEX-EU-132-1I'),
			array('code' => 'S_EXEMPT_44', 'base' => 10, 'category' => 'E', 'vatex' => 'VATEX-EU-135-1'),
		));
		$this->assertContains('EmtvabeWarnMixedExemptReasons', $g['warnings']);
	}

	public function testFranchiseCodeOfTheCompanyKeepsIntraCommunityLines()
	{
		// Review 3, R4: franchise + company code VATEX-FR-FRANCHISE, B2B service to DE
		$r = new EmtvabeVatexResolver(array(array('rate' => 0, 'code' => '', 'core' => '')), EmtvabeVatexResolver::DEFAULT_MAP, 'VATEX-FR-FRANCHISE', true);
		$x = $r->resolve(0, '');
		$this->assertSame(array('VATEX-FR-FRANCHISE', '', 'company'), array($x['vatex'], $x['intent'], $x['source']));
		$b = new EmtvabeReturnBuilder(array(), array('franchise' => true));
		$f = self::de(array('productType' => 1, 'vatex' => $x['vatex'], 'vatIntent' => $x['intent']));
		$this->assertSame('S_IC_SERVICES', $b->item($f)['code']);
		$f = self::de(array('productType' => 1, 'countryCode' => 'US', 'vatNumber' => '', 'vatex' => $x['vatex'], 'vatIntent' => $x['intent']));
		$this->assertSame('S_NONEU_SERVICES', $b->item($f)['code']);
		// A Belgian private customer: franchise, with the company code kept
		$it = $b->item(self::be(array('vatNumber' => '', 'vatex' => $x['vatex'], 'vatIntent' => $x['intent'])));
		$this->assertSame(array('S_FRANCHISE', 'E', 'VATEX-FR-FRANCHISE'), array($it['code'], $it['category'], $it['vatex']));
		// A franchise VATEX on the line itself does not override the country either
		$f = self::de(array('productType' => 1, 'vatIntent' => EmtvabeVatexResolver::I_FRANCHISE));
		$this->assertSame('S_IC_SERVICES', $b->item($f)['code']);
	}

	public function testKnownVatexList()
	{
		$this->assertTrue(EmtvabeVatexResolver::isKnownCode('VATEX-EU-132-1I'));
		$this->assertTrue(EmtvabeVatexResolver::isKnownCode('VATEX-EU-135-1'));
		$this->assertFalse(EmtvabeVatexResolver::isKnownCode('VATEX-EU-XYZ'));
		foreach (EmtvabeVatexResolver::DEFAULT_MAP as $v) {
			$this->assertTrue(EmtvabeVatexResolver::isKnownCode($v), $v);
		}
	}
}
