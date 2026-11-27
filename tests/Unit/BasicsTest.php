<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 */

use PHPUnit\Framework\TestCase;

class BasicsTest extends TestCase
{
	public function testVatNumberNormalisation()
	{
		$this->assertSame('0123456749', EmtvabeVatNumber::belgianDigits('BE 0123.456.749'));
		$this->assertSame('0123456749', EmtvabeVatNumber::belgianDigits('123456749'));
		$this->assertSame('', EmtvabeVatNumber::belgianDigits('FR12345678901'));
		$this->assertSame(array('prefix' => 'EL', 'number' => '123456789'), EmtvabeVatNumber::split('GR123456789'));
		$this->assertSame(array('prefix' => 'EL', 'number' => '123456789'), EmtvabeVatNumber::split('123456789', 'GR'));
		$this->assertSame(array('prefix' => 'NL', 'number' => '123456789B01'), EmtvabeVatNumber::split('nl 1234.56789.B01'));
	}

	public function testBelgianModulo97()
	{
		foreach (array('BE0202239951', '0428759497', 'BE 0417.497.106', '0123456749') as $ok) {
			$this->assertTrue(EmtvabeVatNumber::isValidBelgian($ok), $ok);
		}
		foreach (array('BE0202239952', '0428759496', 'FR12345678901', '') as $ko) {
			$this->assertFalse(EmtvabeVatNumber::isValidBelgian($ko), $ko);
		}
	}

	public function testPeriods()
	{
		$q = new EmtvabePeriod('Q', 2026, 4);
		$this->assertSame('2026-Q4', $q->key());
		$this->assertSame('2026-10-01', $q->start());
		$this->assertSame('2026-12-31', $q->end());
		$this->assertSame(array('date' => '2027-01-25', 'official' => true), $q->dueDate());
		$this->assertSame('2027-Q1', $q->next()->key());
		$this->assertSame('2026-Q3', $q->previous()->key());
		$m = new EmtvabePeriod('M', 2027, 2);
		$this->assertSame('2027-02-28', $m->end());
		$this->assertSame(array('date' => '2027-03-22', 'official' => false), $m->dueDate(), '20/03/2027 is a Saturday');
		$this->assertSame(array('date' => '2027-07-25', 'official' => false), (new EmtvabePeriod('Q', 2027, 2))->dueDate());
		$this->assertSame('2026-M12', EmtvabePeriod::containing('M', '2026-12-31')->key());
		$this->assertSame('2026-Q1', EmtvabePeriod::containing('Q', '2026-03-31')->key());
		$this->assertNull(EmtvabePeriod::fromKey('2026-Q5'));
		$this->assertTrue($q->contains('2026-11-30 10:00:00'));
		$this->assertFalse($q->contains('2027-01-01'));
	}

	public function testInvalidPeriod()
	{
		$this->expectException(InvalidArgumentException::class);
		new EmtvabePeriod('M', 2026, 13);
	}

	public function testMentions()
	{
		$this->assertSame(array('keys' => array('COCONTRACTANT', 'IC_GOODS'), 'warnings' => array()), EmtvabeMentionResolver::resolve(array('S_IC_GOODS', 'S_BE_21', 'S_COCONTRACTANT', 'S_IC_GOODS')));
		$this->assertSame(array('FRANCHISE'), EmtvabeMentionResolver::resolve(array('S_BE_21'), 'franchise')['keys']);
		$this->assertSame(array(), EmtvabeMentionResolver::resolve(array('S_IC_GOODS'), 'normal', 'none')['keys']);
		$r = EmtvabeMentionResolver::resolve(array('S_BE_21'), 'normal', 'reno6');
		$this->assertSame(array('RENO6'), $r['keys']);
		$this->assertSame(array('EmtvabeWarnReno6WithoutRate6'), $r['warnings']);
		$this->assertSame(array(), EmtvabeMentionResolver::resolve(array('S_BE_06', 'S_BE_21'))['keys']);
	}
}
