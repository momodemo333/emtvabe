<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 */

use PHPUnit\Framework\TestCase;

class VatexResolverTest extends TestCase
{
	/** Rows of a Belgian dictionary as emtvabe/emPeppol create them */
	private static function rows($core = null, array $peppol = array())
	{
		$rows = array(array('rowid' => 21, 'rate' => 0, 'code' => '', 'core' => $core === null ? null : ''));
		$i = 30;
		foreach (array('INTRA', 'EXPORT', 'REVERSE', 'EXEMPT') as $c) {
			$rows[] = array('rowid' => $i++, 'rate' => 0, 'code' => $c,
				'core' => $core === null ? null : (isset($core[$c]) ? $core[$c] : ''),
				'empeppol' => isset($peppol[$c]) ? $peppol[$c][0] : '', 'empeppol_category' => isset($peppol[$c]) ? $peppol[$c][1] : '');
		}
		$rows[] = array('rowid' => 22, 'rate' => 21, 'code' => '', 'core' => $core === null ? null : '');
		return $rows;
	}

	private static function line(array $data)
	{
		return EmtvabeLineFact::fromArray(array_merge(array('direction' => EmtvabeLineFact::SALE, 'productType' => 0,
			'countryCode' => 'BE', 'vatNumber' => 'BE0428759497', 'rate' => 0, 'totalHt' => 100, 'totalVat' => 0), $data));
	}

	public function testPositiveRateHasNoVatex()
	{
		$r = new EmtvabeVatexResolver(self::rows());
		$this->assertSame(array('vatex' => '', 'category' => 'S', 'intent' => '', 'source' => ''), $r->resolve(21, ''));
	}

	public function testModuleMapBeforeV24()
	{
		// Dolibarr 18-23: no core column, no emPeppol: the emtvabe correspondence
		$r = new EmtvabeVatexResolver(self::rows());
		$this->assertSame(array('vatex' => 'VATEX-EU-IC', 'category' => 'K', 'intent' => 'INTRA', 'source' => 'module'), $r->resolve(0, 'intra'));
		$this->assertSame('VATEX-EU-G', $r->resolve(0, 'EXPORT')['vatex']);
		$this->assertSame('AE', $r->resolve(0, 'REVERSE')['category']);
		$this->assertSame(array('vatex' => 'VATEX-EU-132', 'category' => 'E', 'intent' => 'EXEMPT', 'source' => 'module'), $r->resolve(0, 'EXEMPT'));
		// Plain 0 %: nothing, zero-rated category
		$this->assertSame(array('vatex' => '', 'category' => 'Z', 'intent' => '', 'source' => ''), $r->resolve(0, ''));
	}

	public function testCoreColumnWinsAndEmptyColumnFallsBack()
	{
		$r = new EmtvabeVatexResolver(self::rows(array('INTRA' => 'VATEX-EU-IC', 'EXEMPT' => 'vatex-eu-135-f')), array('EXEMPT' => 'VATEX-EU-132', 'INTRA' => 'VATEX-EU-G'));
		$this->assertSame(array('vatex' => 'VATEX-EU-IC', 'category' => 'K', 'intent' => 'INTRA', 'source' => 'core'), $r->resolve(0, 'INTRA'));
		$this->assertSame(array('vatex' => 'VATEX-EU-135-F', 'category' => 'E', 'intent' => 'EXEMPT', 'source' => 'core'), $r->resolve(0, 'EXEMPT'));
		// Column present but empty: module correspondence (EXPORT not in the custom map: the code itself)
		$this->assertSame(array('vatex' => '', 'category' => 'G', 'intent' => 'EXPORT', 'source' => ''), $r->resolve(0, 'EXPORT'));
	}

	public function testEmpeppolBeforeModuleAndCategoryKept()
	{
		$r = new EmtvabeVatexResolver(self::rows(null, array('EXEMPT' => array('VATEX-EU-143', 'E'), 'REVERSE' => array('VATEX-EU-AE', 'AE'))));
		$x = $r->resolve(0, 'EXEMPT');
		$this->assertSame('empeppol', $x['source']);
		$this->assertSame('VATEX-EU-143', $x['vatex']);
		$this->assertSame('OTHER', $x['intent']);
		$this->assertSame('module', $r->resolve(0, 'INTRA')['source']);
	}

	public function testCompanyCodeForFranchise()
	{
		$r = new EmtvabeVatexResolver(self::rows(array()), EmtvabeVatexResolver::DEFAULT_MAP, 'VATEX-BE-FRANCHISE', true);
		// The company code is a detail of the franchise, never an operation (review 3, R4)
		$this->assertSame(array('vatex' => 'VATEX-BE-FRANCHISE', 'category' => 'E', 'intent' => '', 'source' => 'company'), $r->resolve(0, ''));
		// A line with its own code keeps it
		$this->assertSame('INTRA', $r->resolve(0, 'INTRA')['intent']);
		// Normal scheme: the constant is not used
		$n = new EmtvabeVatexResolver(self::rows(array()), EmtvabeVatexResolver::DEFAULT_MAP, 'VATEX-BE-FRANCHISE', false);
		$this->assertSame('', $n->resolve(0, '')['vatex']);
		// The core column of the plain 0 % row wins over the constant
		$rows = self::rows(array());
		$rows[0]['core'] = 'VATEX-EU-O';
		$c = new EmtvabeVatexResolver($rows, array(), 'VATEX-BE-FRANCHISE', true);
		$this->assertSame(array('vatex' => 'VATEX-EU-O', 'category' => 'O', 'intent' => 'OUTSIDE', 'source' => 'core'), $c->resolve(0, ''));
	}

	public function testVatexAsVatCodeAndIntents()
	{
		$r = new EmtvabeVatexResolver(array(), array());
		$this->assertSame(array('vatex' => 'VATEX-EU-IC', 'category' => 'K', 'intent' => 'INTRA', 'source' => 'code'), $r->resolve(0, 'VATEX-EU-IC'));
		$this->assertSame('INTRA', $r->resolve(0, 'INTRA')['intent']);
		$this->assertSame('EXEMPT', EmtvabeVatexResolver::intentOfVatex('VATEX-EU-132-1A'));
		$this->assertSame('EXEMPT', EmtvabeVatexResolver::intentOfVatex('VATEX-EU-135'));
		$this->assertSame('OTHER', EmtvabeVatexResolver::intentOfVatex('VATEX-EU-1350'));
		$this->assertSame('OTHER', EmtvabeVatexResolver::intentOfVatex('VATEX-EU-D'));
		$this->assertSame('FRANCHISE', EmtvabeVatexResolver::intentOfVatex('VATEX-FR-FRANCHISE'));
		$this->assertTrue(EmtvabeVatexResolver::isValidCode('VATEX-EU-132-1A'));
		$this->assertFalse(EmtvabeVatexResolver::isValidCode('EU-IC'));
		$this->assertFalse(EmtvabeVatexResolver::isValidCode("VATEX-EU-IC'"));
	}

	public function testFillProposals()
	{
		$rows = self::rows(array('INTRA' => 'VATEX-EU-IC', 'EXEMPT' => 'VATEX-EU-135'), array('REVERSE' => array('VATEX-EU-AE', 'AE')));
		$p = EmtvabeVatexResolver::fillProposals($rows, EmtvabeVatexResolver::DEFAULT_MAP);
		$this->assertSame(array(
			array('rowid' => 31, 'code' => 'EXPORT', 'vatex' => 'VATEX-EU-G', 'source' => 'module'),
			array('rowid' => 32, 'code' => 'REVERSE', 'vatex' => 'VATEX-EU-AE', 'source' => 'empeppol'),
		), $p['fill']);
		$this->assertSame(array(array('rowid' => 33, 'code' => 'EXEMPT', 'core' => 'VATEX-EU-135', 'proposed' => 'VATEX-EU-132')), $p['conflicts']);
		// Before v24 (no column): nothing to fill
		$this->assertSame(array('fill' => array(), 'conflicts' => array()), EmtvabeVatexResolver::fillProposals(self::rows(), EmtvabeVatexResolver::DEFAULT_MAP));
	}

	public function testClassifierUsesResolvedIntent()
	{
		$c = new EmtvabeClassifier();
		// A custom code mapped to VATEX-EU-IC through the core column
		$rows = self::rows(array());
		$rows[] = array('rate' => 0, 'code' => 'ICL', 'core' => 'VATEX-EU-IC');
		$r = new EmtvabeVatexResolver($rows, array());
		$f = self::line(array('vatCode' => 'ICL', 'countryCode' => 'FR', 'vatNumber' => 'FR40303265045'));
		$x = $r->resolve(0, 'ICL');
		$f->vatIntent = $x['intent'];
		$this->assertSame(EmtvabeClassifier::S_IC_GOODS, $c->classify($f)['code']);

		// Unknown VAT code, no resolution: unchanged behaviour (blocking for a Belgian customer)
		$f = self::line(array('vatCode' => 'ICL'));
		$this->assertSame('', $c->classify($f)['code']);

		// Same line, intent not resolved (vatIntent null): classic codes still work
		$f = self::line(array('vatCode' => 'REVERSE'));
		$this->assertSame(EmtvabeClassifier::S_COCONTRACTANT, $c->classify($f)['code']);

		// A VATEX code emtvabe does not interpret: warning, then country rules
		$f = self::line(array('vatCode' => 'X', 'countryCode' => 'US', 'vatNumber' => ''));
		$f->vatIntent = EmtvabeVatexResolver::I_OTHER;
		$res = $c->classify($f);
		$this->assertSame(EmtvabeClassifier::S_EXPORT, $res['code']);
		$this->assertSame('EmtvabeAlertVatexNotHandled', $res['alerts'][0]['key']);

		// Franchise code: S_FRANCHISE only for a seller under the franchise
		$f = self::line(array());
		$f->vatIntent = EmtvabeVatexResolver::I_FRANCHISE;
		$this->assertSame(EmtvabeClassifier::S_FRANCHISE, (new EmtvabeClassifier(array('franchise' => true)))->classify($f)['code']);
		$res = $c->classify($f);
		$this->assertSame('', $res['code']);
		$this->assertSame('EmtvabeAlertVatexFranchiseNotFranchise', $res['alerts'][0]['key']);

		// Purchase from a Belgian supplier, reverse charge through VATEX-EU-AE
		$p = EmtvabeLineFact::fromArray(array('direction' => EmtvabeLineFact::PURCHASE, 'productType' => 1, 'countryCode' => 'BE',
			'vatNumber' => 'BE0428759497', 'rate' => 0, 'totalHt' => 100, 'totalVat' => 0, 'vatCode' => 'AUTOLIQ'));
		$p->vatIntent = EmtvabeVatexResolver::intentOfVatex('VATEX-EU-AE');
		$this->assertSame(EmtvabeClassifier::P_COCONTRACTANT, $c->classify($p)['code']);
	}
}
