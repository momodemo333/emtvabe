<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 */

use PHPUnit\Framework\TestCase;

/**
 * Language files: same keys in the three languages, and every value survives
 * the sprintf() done by Translate::trans() of Dolibarr (a "%" at the end of a
 * value throws a ValueError that kills the page).
 */
class LangFilesTest extends TestCase
{
	/**
	 * @param string $lang Language
	 * @return array<string,string>
	 */
	private function load($lang)
	{
		$out = array();
		foreach (file(EMTVABE_MODULE_DIR . '/langs/' . $lang . '/emtvabe.lang', FILE_IGNORE_NEW_LINES) as $l) {
			if ($l === '' || $l[0] === '#' || strpos($l, '=') === false) {
				continue;
			}
			list($k, $v) = array_map('trim', explode('=', $l, 2));
			$out[$k] = $v;
		}
		return $out;
	}

	public function testSameKeys()
	{
		$fr = array_keys($this->load('fr_FR'));
		sort($fr);
		foreach (array('nl_NL', 'en_US') as $l) {
			$k = array_keys($this->load($l));
			sort($k);
			$this->assertSame($fr, $k, $l);
		}
	}

	public function testValuesSurviveDolibarrSprintf()
	{
		foreach (array('fr_FR', 'nl_NL', 'en_US') as $l) {
			foreach ($this->load($l) as $k => $v) {
				// Same pre-processing as Translate::trans() (Dolibarr 21-23)
				$str = preg_replace('/([^%])%([^%0sdmYIMpHSBb])/', '\1__percent_with_bad_specifier__\2', $v);
				try {
					$res = sprintf($str, 'A', 'B', 'C', 'D');
				} catch (\Throwable $e) {
					$this->fail($l . ' ' . $k . ': ' . $e->getMessage());
				}
				$this->assertIsString($res);
				// Dolibarr 18-19: plain sprintf, no pre-processing; a lone "%"
				// throws a ValueError (fatal) or eats a parameter ("% s").
				try {
					$raw = sprintf($v, 'A', 'B', 'C', 'D');
				} catch (\Throwable $e) {
					$this->fail($l . ' ' . $k . ' (Dolibarr 18-19): ' . $e->getMessage());
				}
				if (strpos($v, '%s') === false) {
					$this->assertSame(str_replace('%%', '%', $v), $raw, $l . ' ' . $k . ' (Dolibarr 18-19)');
				}
			}
		}
	}
}
