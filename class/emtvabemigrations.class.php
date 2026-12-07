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
 * \file    class/emtvabemigrations.class.php
 * \ingroup emtvabe
 * \brief   Versioned, idempotent setup of what emtvabe needs in the database:
 *          tables, extrafields, default purchase profiles, Belgian VAT codes.
 *
 * Dolibarr does not replay init() when module files are updated, so this also
 * runs from the printCommonFooter hook when EMTVABE_DB_VERSION differs from
 * MODULE_VERSION. MODULE_VERSION must be bumped with the descriptor version.
 */

dol_include_once('/emtvabe/class/emtvabemigrationhelper.class.php');
dol_include_once('/emtvabe/class/emtvabegridmapper.class.php');
dol_include_once('/emtvabe/class/emtvabeclassifier.class.php');
dol_include_once('/emtvabe/class/emtvabevatexsource.class.php');

class EmtvabeMigrations
{
	/** Keep in sync with modEmtvabe::$version */
	const MODULE_VERSION = '1.2.0';

	/** Tables of the module, in creation order */
	const TABLES = array('emtvabe_declaration', 'emtvabe_declaration_grid', 'emtvabe_declaration_line', 'emtvabe_adjustment', 'emtvabe_profile', 'emtvabe_event');

	/**
	 * Belgian VAT codes at 0 % (same values as emPeppol creates, so that both
	 * modules share them): code => note.
	 */
	const VAT_CODES = array(
		'INTRA' => 'Livraison intracommunautaire / Intra-community supply (art. 39bis)',
		'EXPORT' => 'Exportation / Export (art. 39)',
		'REVERSE' => 'Autoliquidation / Reverse charge',
		'EXEMPT' => 'Exemption (art. 44)',
	);

	/**
	 * @param DoliDB $db Database handler
	 * @return EmtvabeMigrationHelper
	 */
	public static function createHelper($db)
	{
		$helper = new EmtvabeMigrationHelper($db, 'emtvabe', self::MODULE_VERSION);
		$helper->addCallbackMigration('1.0.0', function ($db) {
			return self::check(self::ensureTables($db), 'tables');
		});
		$helper->addCallbackMigration('1.0.0', function ($db) use ($helper) {
			// Column added during the 1.0.0 development: databases created before.
			$helper->addColumnIfMissing('emtvabe_adjustment', 'fk_declaration_source', 'integer NULL');
			return self::check(self::columnExists($db, 'emtvabe_adjustment', 'fk_declaration_source'), 'adjustment source column');
		});
		$helper->addCallbackMigration('1.0.0', function ($db) {
			return self::check(self::ensureExtrafields($db), 'extrafields');
		});
		$helper->addCallbackMigration('1.0.0', function ($db) {
			return self::check(self::ensureProfiles($db), 'purchase profiles');
		});
		$helper->addCallbackMigration('1.0.0', function ($db) {
			return self::check(self::ensureVatCodes($db), 'VAT codes');
		});
		$helper->addCallbackMigration('1.0.0', function ($db) {
			return self::check(self::initSettings($db), 'settings');
		});
		$helper->addCallbackMigration('1.1.0', function ($db) {
			return self::check(self::initVatexMap($db), 'VATEX correspondence');
		});
		// 1.2.0: archived XML files leave the documents directory of the module
		// (served by document.php to the "read" right) for a private directory.
		$helper->addCallbackMigration('1.2.0', function ($db) {
			return self::check(self::moveArchives(), 'XML archives 1.2.0');
		});
		return $helper;
	}

	/**
	 * Move the archived XML files of every entity from DOL_DATA_ROOT[/n]/emtvabe
	 * to DOL_DATA_ROOT[/n]/emtvabe_private. Idempotent; a file already present
	 * at destination with another content is kept under a suffixed name.
	 *
	 * @param string $dataRoot Data root (tests); DOL_DATA_ROOT by default
	 * @return bool
	 */
	public static function moveArchives($dataRoot = '')
	{
		$dataRoot = rtrim($dataRoot !== '' ? $dataRoot : DOL_DATA_ROOT, '/');
		$ok = true;
		$roots = array($dataRoot);
		foreach ((array) glob($dataRoot . '/[0-9]*', GLOB_ONLYDIR) as $d) {
			if (preg_match('/^\d+$/', basename($d))) {
				$roots[] = $d;
			}
		}
		foreach ($roots as $root) {
			foreach (array('declarations', 'intracom', 'clientlisting') as $sub) {
				$from = $root . '/emtvabe/' . $sub;
				if (!is_dir($from)) {
					continue;
				}
				$to = $root . '/emtvabe_private/' . $sub;
				if (!is_dir($to) && !@mkdir($to, 0770, true) && !is_dir($to)) {
					$ok = false;
					continue;
				}
				foreach ((array) scandir($from) as $name) {
					$src = $from . '/' . $name;
					if ($name === '.' || $name === '..' || !is_file($src)) {
						continue;
					}
					$dst = $to . '/' . $name;
					if (is_file($dst)) {
						if (hash_file('sha256', $dst) === hash_file('sha256', $src)) {
							$ok = @unlink($src) && $ok;
							continue;
						}
						$i = 1;
						while (is_file($dst . '.moved-' . $i)) {
							$i++;
						}
						$dst .= '.moved-' . $i;
					}
					$ok = @rename($src, $dst) && $ok;
				}
				// Removed only when empty.
				@rmdir($from);
			}
		}
		return $ok;
	}

	/**
	 * @param bool   $ok   Result
	 * @param string $what Step
	 * @return bool
	 * @throws Exception
	 */
	private static function check($ok, $what)
	{
		if (!$ok) {
			throw new Exception('emtvabe migration step failed: ' . $what);
		}
		return true;
	}

	/**
	 * Run pending migrations once per request (stops after 3 failures for a version).
	 *
	 * @param DoliDB $db Database handler
	 * @return void
	 */
	public static function runIfNeeded($db)
	{
		static $done = false;
		if ($done) {
			return;
		}
		$done = true;
		if (getDolGlobalString('EMTVABE_DB_VERSION') === self::MODULE_VERSION) {
			return;
		}
		$failKey = 'EMTVABE_MIGRATION_FAILED';
		$fails = getDolGlobalString($failKey);
		$count = (strpos($fails, self::MODULE_VERSION . ':') === 0) ? (int) substr($fails, strlen(self::MODULE_VERSION) + 1) : 0;
		if ($count >= 3) {
			return;
		}
		$result = self::createHelper($db)->migrateIfNeeded();
		if (!function_exists('dolibarr_set_const')) {
			require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
		}
		global $conf;
		if (!empty($result['errors'])) {
			dol_syslog('emtvabe: auto-migration errors: ' . implode(' | ', $result['errors']), LOG_ERR);
			dolibarr_set_const($db, $failKey, self::MODULE_VERSION . ':' . ($count + 1), 'chaine', 0, '', $conf->entity);
		} elseif ($count > 0) {
			dolibarr_del_const($db, $failKey, $conf->entity);
		}
	}

	/**
	 * Expected schema, for the diagnostic of the setup page.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function getExpectedSchema()
	{
		return array(
			'emtvabe_declaration' => array('period_type' => 'char', 'period_year' => 'int', 'period_num' => 'int', 'status' => 'smallint', 'xml_sha256' => 'varchar'),
			'emtvabe_declaration_grid' => array('fk_declaration' => 'int', 'grid' => 'varchar', 'carry_out' => 'double', 'amount_final' => 'double'),
			'emtvabe_declaration_line' => array('fk_declaration' => 'int', 'fk_source_line' => 'int', 'grid' => 'varchar', 'amount' => 'double', 'line_hash' => 'varchar', 'regularized' => 'smallint'),
			'emtvabe_adjustment' => array('fk_declaration' => 'int', 'grid' => 'varchar', 'amount' => 'double', 'label' => 'varchar', 'fk_declaration_source' => 'int'),
			'emtvabe_profile' => array('code' => 'varchar', 'grid' => 'varchar', 'deductible_pct' => 'double', 'rc_rate' => 'double'),
			'emtvabe_event' => array('code' => 'varchar', 'data' => 'text'),
			'societe_extrafields' => array('emtvabe_profile' => 'varchar', 'emtvabe_supplier_vat' => 'varchar'),
			'product_extrafields' => array('emtvabe_profile' => 'varchar'),
			'facture_extrafields' => array('emtvabe_operation' => 'varchar', 'emtvabe_mention' => 'varchar'),
			'facturedet_extrafields' => array('emtvabe_operation' => 'varchar'),
			'facture_fourn_extrafields' => array('emtvabe_operation' => 'varchar'),
			'facture_fourn_det_extrafields' => array('emtvabe_operation' => 'varchar', 'emtvabe_profile' => 'varchar', 'emtvabe_rc_rate' => 'double'),
		);
	}

	/**
	 * @param DoliDB $db    Database handler
	 * @param string $table Table without prefix
	 * @return bool
	 */
	public static function tableExists($db, $table)
	{
		$resql = $db->query("SHOW TABLES LIKE '" . $db->escape(MAIN_DB_PREFIX . $table) . "'");
		return $resql && $db->num_rows($resql) > 0;
	}

	/**
	 * @param DoliDB $db     Database handler
	 * @param string $table  Table without prefix
	 * @param string $column Column
	 * @return bool
	 */
	public static function columnExists($db, $table, $column)
	{
		$resql = $db->query("SHOW COLUMNS FROM " . MAIN_DB_PREFIX . $table . " LIKE '" . $db->escape($column) . "'");
		return $resql && $db->num_rows($resql) > 0;
	}

	/**
	 * Create the module tables when missing (file-only upgrade path).
	 *
	 * @param DoliDB $db Database handler
	 * @return bool
	 */
	public static function ensureTables($db)
	{
		$dir = dol_buildpath('/emtvabe/sql/', 0);
		$ok = true;
		foreach (self::TABLES as $table) {
			if (self::tableExists($db, $table)) {
				continue;
			}
			foreach (array($dir . 'llx_' . $table . '.sql', $dir . 'llx_' . $table . '.key.sql') as $file) {
				$content = preg_replace('/^--.*$/m', '', (string) @file_get_contents($file));
				foreach (preg_split('/;\s*(\r?\n|$)/', $content) as $stmt) {
					$stmt = trim($stmt);
					if ($stmt === '') {
						continue;
					}
					if (!$db->query(str_replace('llx_', MAIN_DB_PREFIX, $stmt))) {
						dol_syslog('emtvabe: ensureTables ' . $db->lasterror(), LOG_ERR);
						$ok = false;
					}
				}
			}
		}
		return $ok;
	}

	/**
	 * Options of the select extrafields.
	 *
	 * @param string[] $codes  Codes
	 * @param string   $prefix Translation prefix
	 * @return array{options:array<string,string>}
	 */
	private static function options(array $codes, $prefix)
	{
		$o = array();
		foreach ($codes as $c) {
			$o[$c] = $prefix . $c;
		}
		return array('options' => $o);
	}

	/**
	 * Create (or repair) every extrafield used by the module.
	 *
	 * @param DoliDB $db Database handler
	 * @return bool
	 */
	public static function ensureExtrafields($db)
	{
		require_once DOL_DOCUMENT_ROOT . '/core/class/extrafields.class.php';
		$ef = new ExtraFields($db);
		$on = "isModEnabled('emtvabe')";
		$profiles = self::options(array_keys(EmtvabeGridMapper::defaultProfiles()), 'EmtvabeProfile_');
		$sale = self::options(EmtvabeClassifier::saleCodes(), 'EmtvabeOp_');
		$purchase = self::options(EmtvabeClassifier::purchaseCodes(), 'EmtvabeOp_');
		$ok = true;
		// Visible on the third party and product cards: defaults used by the return.
		$ok = self::addField($ef, 'emtvabe_profile', 'EmtvabeFieldProfile', 'select', 950, '20', 'societe', $profiles, '1', 'EmtvabeFieldProfileHelp', $on) && $ok;
		$ok = self::addField($ef, 'emtvabe_supplier_vat', 'EmtvabeFieldSupplierVat', 'select', 951, '10', 'societe', self::options(array('foreign', 'belgian'), 'EmtvabeSupplierVat_'), '1', 'EmtvabeFieldSupplierVatHelp', $on) && $ok;
		$ok = self::addField($ef, 'emtvabe_profile', 'EmtvabeFieldProfile', 'select', 950, '20', 'product', $profiles, '1', 'EmtvabeFieldProfileHelp', $on) && $ok;
		// Invoice: renovation 6 % mention chosen when the invoice is made.
		$ok = self::addField($ef, 'emtvabe_mention', 'EmtvabeFieldMention', 'select', 950, '10', 'facture', self::options(array('reno6', 'none'), 'EmtvabeMentionChoice_'), '1', 'EmtvabeFieldMentionHelp', $on) && $ok;
		// Overrides: edited from the "Belgian VAT" tab of the invoices, never in forms.
		$ok = self::addField($ef, 'emtvabe_operation', 'EmtvabeFieldOperation', 'select', 951, '20', 'facture', $sale, '0', '', $on) && $ok;
		$ok = self::addField($ef, 'emtvabe_operation', 'EmtvabeFieldOperation', 'select', 950, '20', 'facturedet', $sale, '0', '', $on) && $ok;
		$ok = self::addField($ef, 'emtvabe_operation', 'EmtvabeFieldOperation', 'select', 950, '20', 'facture_fourn', $purchase, '0', '', $on) && $ok;
		$ok = self::addField($ef, 'emtvabe_operation', 'EmtvabeFieldOperation', 'select', 950, '20', 'facture_fourn_det', $purchase, '0', '', $on) && $ok;
		$ok = self::addField($ef, 'emtvabe_profile', 'EmtvabeFieldProfile', 'select', 951, '20', 'facture_fourn_det', $profiles, '0', '', $on) && $ok;
		$ok = self::addField($ef, 'emtvabe_rc_rate', 'EmtvabeFieldRcRate', 'double', 952, '24,8', 'facture_fourn_det', '', '0', '', $on) && $ok;
		return $ok;
	}

	/**
	 * Add one extrafield if missing (all entities).
	 *
	 * @param ExtraFields  $ef      Extrafields handler
	 * @param string       $name    Attribute
	 * @param string       $label   Label (translation key)
	 * @param string       $type    Type
	 * @param int          $pos     Position
	 * @param string       $size    Size
	 * @param string       $element Element type
	 * @param array|string $param   Param
	 * @param string       $list    Visibility
	 * @param string       $help    Help (translation key)
	 * @param string       $enabled Enabled condition
	 * @return bool
	 */
	private static function addField($ef, $name, $label, $type, $pos, $size, $element, $param, $list, $help, $enabled)
	{
		$resql = $ef->db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "extrafields WHERE name = '" . $ef->db->escape($name) . "' AND elementtype = '" . $ef->db->escape($element) . "'");
		if ($resql && $ef->db->num_rows($resql) > 0) {
			$table = $element . '_extrafields';
			if (self::tableExists($ef->db, $table) && !self::columnExists($ef->db, $table, $name)) {
				$colType = ($type === 'double') ? 'double(24,8)' : 'varchar(' . (int) $size . ')';
				return (bool) $ef->db->query("ALTER TABLE " . MAIN_DB_PREFIX . $table . " ADD COLUMN " . $name . " " . $colType . " NULL");
			}
			return true;
		}
		$res = $ef->addExtraField($name, $label, $type, $pos, $size, $element, 0, 0, '', $param, 1, '', $list, $help, '', '0', 'emtvabe@emtvabe', $enabled, 0, 0);
		if ($res <= 0) {
			dol_syslog('emtvabe: addExtraField ' . $element . '.' . $name . ' failed: ' . $ef->error, LOG_ERR);
			return false;
		}
		return true;
	}

	/**
	 * Default purchase profiles of the current entity (existing rows untouched).
	 *
	 * @param DoliDB $db Database handler
	 * @return bool
	 */
	public static function ensureProfiles($db)
	{
		global $conf;
		$entity = (int) $conf->entity;
		$ok = true;
		$pos = 0;
		foreach (EmtvabeGridMapper::defaultProfiles() as $code => $p) {
			$pos += 10;
			$resql = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "emtvabe_profile WHERE entity = " . $entity . " AND code = '" . $db->escape($code) . "'");
			if ($resql && $db->num_rows($resql) > 0) {
				continue;
			}
			$sql = "INSERT INTO " . MAIN_DB_PREFIX . "emtvabe_profile (entity, code, grid, deductible_pct, rc_rate, active, position) VALUES ("
				. $entity . ", '" . $db->escape($code) . "', " . ($p['grid'] === '' ? 'NULL' : "'" . $db->escape($p['grid']) . "'") . ", "
				. (float) $p['pct'] . ", NULL, 1, " . $pos . ")";
			$ok = (bool) $db->query($sql) && $ok;
		}
		return $ok;
	}

	/**
	 * Belgian VAT codes at 0 % in the dictionary of rates, when missing.
	 *
	 * @param DoliDB $db Database handler
	 * @return bool
	 */
	public static function ensureVatCodes($db)
	{
		$resql = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "c_country WHERE code = 'BE'");
		$o = $resql ? $db->fetch_object($resql) : null;
		if (!$o) {
			return true;
		}
		$fkPays = (int) $o->rowid;
		global $conf;
		$hasEntity = self::columnExists($db, 'c_tva', 'entity');
		$hasType = self::columnExists($db, 'c_tva', 'type_vat');
		$hasVatex = self::columnExists($db, 'c_tva', 'einvoice_vatex');
		$map = EmtvabeVatexResolver::DEFAULT_MAP;
		$ok = true;
		foreach (self::VAT_CODES as $code => $note) {
			$resql = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "c_tva WHERE fk_pays = " . $fkPays . " AND code = '" . $db->escape($code) . "'" . ($hasEntity ? " AND entity = " . (int) $conf->entity : ""));
			if ($resql && $db->num_rows($resql) > 0) {
				continue;
			}
			$vatex = ($hasVatex && isset($map[$code])) ? $map[$code] : ''; // Dolibarr 24+: the row carries its VATEX code
			$sql = "INSERT INTO " . MAIN_DB_PREFIX . "c_tva (fk_pays, code, taux, localtax1, localtax1_type, localtax2, localtax2_type, recuperableonly, note, active"
				. ($hasEntity ? ", entity" : "") . ($hasType ? ", type_vat" : "") . ($vatex !== '' ? ", einvoice_vatex" : "")
				. ") VALUES (" . $fkPays . ", '" . $db->escape($code) . "', 0, '0', '0', '0', '0', 0, '" . $db->escape($note) . "', 1"
				. ($hasEntity ? ", " . (int) $conf->entity : "") . ($hasType ? ", 0" : "") . ($vatex !== '' ? ", '" . $db->escape($vatex) . "'" : "") . ")";
			if (!$db->query($sql)) {
				dol_syslog('emtvabe: VAT code ' . $code . ': ' . $db->lasterror(), LOG_WARNING);
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * Correspondence VAT code => VATEX of emtvabe, used when the core does not
	 * carry the code (Dolibarr < 24, or column left empty). Kept as it is on
	 * every later run and across a Dolibarr upgrade.
	 *
	 * @param DoliDB $db Database handler
	 * @return bool
	 */
	public static function initVatexMap($db)
	{
		global $conf;
		if (getDolGlobalString(EmtvabeVatexSource::MAP_CONST) !== '') {
			return true;
		}
		if (!function_exists('dolibarr_set_const')) {
			require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
		}
		return dolibarr_set_const($db, EmtvabeVatexSource::MAP_CONST, json_encode(EmtvabeVatexResolver::DEFAULT_MAP), 'chaine', 0, '', $conf->entity) > 0;
	}

	/**
	 * Initial periodicity from the core setting MAIN_INFO_VAT_RETURN.
	 *
	 * @param DoliDB $db Database handler
	 * @return bool
	 */
	public static function initSettings($db)
	{
		global $conf;
		if (getDolGlobalString('EMTVABE_PERIODICITY') !== '') {
			return true;
		}
		if (!function_exists('dolibarr_set_const')) {
			require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
		}
		$type = getDolGlobalInt('MAIN_INFO_VAT_RETURN') === 1 ? 'M' : 'Q';
		return dolibarr_set_const($db, 'EMTVABE_PERIODICITY', $type, 'chaine', 0, '', $conf->entity) > 0;
	}
}
