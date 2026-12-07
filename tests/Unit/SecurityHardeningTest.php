<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 */

use PHPUnit\Framework\TestCase;

/**
 * Hardening of 1.2.0: CSV cells, private archive directory.
 */
class SecurityHardeningTest extends TestCase
{
	/** @var string */
	private $tmp = '';

	public static function setUpBeforeClass(): void
	{
		if (!function_exists('dol_include_once')) {
			/**
			 * @param string $relpath Dolibarr relative path
			 * @return bool
			 */
			function dol_include_once($relpath)
			{
				$file = EMTVABE_MODULE_DIR . '/' . preg_replace('#^/?emtvabe/#', '', (string) $relpath);
				return is_file($file) ? (bool) include_once $file : false;
			}
		}
		require_once EMTVABE_MODULE_DIR . '/lib/emtvabe.lib.php';
		require_once EMTVABE_MODULE_DIR . '/class/emtvabemigrations.class.php';
	}

	protected function setUp(): void
	{
		$this->tmp = sys_get_temp_dir() . '/emtvabe-test-' . bin2hex(random_bytes(6));
		mkdir($this->tmp, 0700, true);
	}

	protected function tearDown(): void
	{
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($it as $f) {
			$f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
		}
		rmdir($this->tmp);
	}

	/**
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function cells(): array
	{
		return array(
			'text' => array('ACME SRL', 'ACME SRL'),
			'empty' => array('', ''),
			'negative number' => array('-12.50', '-12.50'),
			'positive number' => array('+3', '+3'),
			'equal' => array('=1+1', "'=1+1"),
			'plus' => array('+cmd|x', "'+cmd|x"),
			'minus' => array('-cmd|x', "'-cmd|x"),
			'at' => array('@SUM(A1)', "'@SUM(A1)"),
			'tab' => array("\t=1+1", "'\t=1+1"),
			'carriage return' => array("\r=1+1", "'\r=1+1"),
			'line feed' => array("\n=1+1", "'\n=1+1"),
			'tab then number' => array("\t12", "'\t12"),
		);
	}

	/**
	 * @dataProvider cells
	 * @param string $in       Value
	 * @param string $expected Cell
	 * @return void
	 */
	public function testCsvCell(string $in, string $expected): void
	{
		$this->assertSame($expected, emtvabe_csv_cell($in));
	}

	public function testArchivesMoveToThePrivateDirectory(): void
	{
		$root = $this->tmp;
		mkdir($root . '/emtvabe/declarations', 0700, true);
		mkdir($root . '/emtvabe/temp', 0700, true);
		mkdir($root . '/3/emtvabe/intracom', 0700, true);
		mkdir($root . '/notanentity/emtvabe/intracom', 0700, true);
		file_put_contents($root . '/emtvabe/declarations/a.xml', 'A');
		file_put_contents($root . '/emtvabe/temp/keep.txt', 'T');
		file_put_contents($root . '/3/emtvabe/intracom/b.xml', 'B');
		file_put_contents($root . '/notanentity/emtvabe/intracom/c.xml', 'C');

		$this->assertTrue(EmtvabeMigrations::moveArchives($root));

		$this->assertFileDoesNotExist($root . '/emtvabe/declarations/a.xml');
		$this->assertSame('A', file_get_contents($root . '/emtvabe_private/declarations/a.xml'));
		$this->assertSame('B', file_get_contents($root . '/3/emtvabe_private/intracom/b.xml'));
		$this->assertFileExists($root . '/emtvabe/temp/keep.txt', 'other folders of the module are left alone');
		$this->assertFileExists($root . '/notanentity/emtvabe/intracom/c.xml', 'only numeric entity folders are handled');
		$this->assertDirectoryDoesNotExist($root . '/emtvabe/declarations');

		$this->assertTrue(EmtvabeMigrations::moveArchives($root), 'second run is a no-op');
		$this->assertSame('A', file_get_contents($root . '/emtvabe_private/declarations/a.xml'));
	}

	public function testAnExistingArchiveIsNeverOverwritten(): void
	{
		$root = $this->tmp;
		mkdir($root . '/emtvabe/declarations', 0700, true);
		mkdir($root . '/emtvabe_private/declarations', 0700, true);
		file_put_contents($root . '/emtvabe/declarations/a.xml', 'OLD');
		file_put_contents($root . '/emtvabe/declarations/same.xml', 'SAME');
		file_put_contents($root . '/emtvabe_private/declarations/a.xml', 'NEW');
		file_put_contents($root . '/emtvabe_private/declarations/same.xml', 'SAME');

		$this->assertTrue(EmtvabeMigrations::moveArchives($root));

		$this->assertSame('NEW', file_get_contents($root . '/emtvabe_private/declarations/a.xml'));
		$this->assertSame('OLD', file_get_contents($root . '/emtvabe_private/declarations/a.xml.moved-1'));
		$this->assertFileDoesNotExist($root . '/emtvabe/declarations/same.xml');
		$this->assertFileDoesNotExist($root . '/emtvabe_private/declarations/same.xml.moved-1');
	}
}
