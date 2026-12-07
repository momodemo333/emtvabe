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
 * \file    class/emtvabevatexsource.class.php
 * \ingroup emtvabe
 * \brief   Reads what EmtvabeVatexResolver needs from the database: the rows
 *          of the VAT rate dictionary of the seller country, the core column
 *          einvoice_vatex (Dolibarr 24+, detected from the schema, not from
 *          the version number), the emPeppol table when present, and the
 *          correspondence of emtvabe (constant EMTVABE_VATEX_MAP, JSON).
 *          Also fills the core column on request (setup page).
 */

require_once __DIR__ . '/emtvabevatexresolver.class.php';

class EmtvabeVatexSource
{
	const MAP_CONST = 'EMTVABE_VATEX_MAP';

	/** @var array<string,bool> */
	private static $columns = array();

	/**
	 * @param DoliDB $db     Database handler
	 * @param string $table  Table without prefix
	 * @param string $column Column
	 * @return bool
	 */
	public static function columnExists($db, $table, $column)
	{
		$k = $table . '.' . $column;
		if (!isset(self::$columns[$k])) {
			$resql = $db->query("SHOW COLUMNS FROM " . MAIN_DB_PREFIX . $table . " LIKE '" . $db->escape($column) . "'");
			self::$columns[$k] = $resql && $db->num_rows($resql) > 0;
		}
		return self::$columns[$k];
	}

	/**
	 * Forget the schema cache (tests, after a core upgrade in the same request).
	 *
	 * @return void
	 */
	public static function resetCache()
	{
		self::$columns = array();
	}

	/**
	 * @param DoliDB $db Database handler
	 * @return bool The core manages VATEX codes (column llx_c_tva.einvoice_vatex)
	 */
	public static function hasCoreColumn($db)
	{
		return self::columnExists($db, 'c_tva', 'einvoice_vatex');
	}

	/**
	 * @param DoliDB $db Database handler
	 * @return bool The emPeppol correspondence table is usable
	 */
	public static function hasEmpeppolTable($db)
	{
		if (!isset(self::$columns['empeppol_vatex_map'])) {
			// SHOW TABLES first: SHOW COLUMNS on a missing table logs an SQL error
			$resql = $db->query("SHOW TABLES LIKE '" . $db->escape(MAIN_DB_PREFIX . 'empeppol_vatex_map') . "'");
			self::$columns['empeppol_vatex_map'] = $resql && $db->num_rows($resql) > 0;
		}
		return self::$columns['empeppol_vatex_map'] && self::columnExists($db, 'empeppol_vatex_map', 'vatex_code') && self::columnExists($db, 'empeppol_vatex_map', 'fk_c_tva');
	}

	/**
	 * Correspondence of emtvabe: VAT code => VATEX.
	 *
	 * @return array<string,string>
	 */
	public static function moduleMap()
	{
		$raw = getDolGlobalString(self::MAP_CONST);
		if ($raw === '') {
			return EmtvabeVatexResolver::DEFAULT_MAP;
		}
		$map = json_decode($raw, true);
		if (!is_array($map)) {
			return EmtvabeVatexResolver::DEFAULT_MAP;
		}
		$out = array();
		foreach ($map as $code => $vatex) {
			if (is_string($code) && is_string($vatex)) {
				$out[strtoupper(trim($code))] = EmtvabeVatexResolver::clean($vatex);
			}
		}
		return $out;
	}

	/**
	 * Store the correspondence of emtvabe.
	 *
	 * @param DoliDB               $db  Database handler
	 * @param array<string,string> $map VAT code => VATEX ('' removes the code)
	 * @return bool
	 */
	public static function saveModuleMap($db, array $map)
	{
		global $conf;
		$clean = array();
		foreach ($map as $code => $vatex) {
			$code = strtoupper(trim((string) $code));
			$vatex = EmtvabeVatexResolver::clean($vatex);
			if ($code !== '' && $vatex !== '' && EmtvabeVatexResolver::isValidCode($vatex)) {
				$clean[$code] = $vatex;
			}
		}
		ksort($clean);
		if (!function_exists('dolibarr_set_const')) {
			require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
		}
		return dolibarr_set_const($db, self::MAP_CONST, json_encode($clean), 'chaine', 0, '', $conf->entity) > 0;
	}

	/**
	 * @param DoliDB $db Database handler
	 * @return int Country id of the seller (Belgium by default)
	 */
	public static function sellerCountryId($db)
	{
		global $mysoc;
		$code = (is_object($mysoc) && !empty($mysoc->country_code)) ? (string) $mysoc->country_code : 'BE';
		$resql = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "c_country WHERE code = '" . $db->escape($code) . "'");
		$o = $resql ? $db->fetch_object($resql) : null;
		return $o ? (int) $o->rowid : 0;
	}

	/**
	 * Rows of the VAT dictionary of the seller country, with every source.
	 *
	 * @param DoliDB $db         Database handler
	 * @param bool   $activeOnly Only active rows
	 * @return array<int,array{rowid:int,rate:float,code:string,active:int,note:string,core:?string,empeppol:string,empeppol_category:string}>
	 *         core is null when the core column does not exist
	 */
	public static function rows($db, $activeOnly = false)
	{
		global $conf;
		$fkPays = self::sellerCountryId($db);
		if ($fkPays <= 0) {
			return array();
		}
		$core = self::hasCoreColumn($db);
		$peppol = self::hasEmpeppolTable($db);
		$hasEntity = self::columnExists($db, 'c_tva', 'entity');
		$sql = "SELECT t.rowid, t.taux, t.code, t.active, t.note" . ($core ? ", t.einvoice_vatex" : "")
			. ($peppol ? ", m.vatex_code as peppol_vatex, m.peppol_category" : "")
			. " FROM " . MAIN_DB_PREFIX . "c_tva as t";
		if ($peppol) {
			$sql .= " LEFT JOIN " . MAIN_DB_PREFIX . "empeppol_vatex_map as m ON m.fk_c_tva = t.rowid AND m.active = 1"
				. (self::columnExists($db, 'empeppol_vatex_map', 'entity') ? " AND m.entity = " . (int) $conf->entity : "");
		}
		$sql .= " WHERE t.fk_pays = " . $fkPays . ($hasEntity ? " AND t.entity IN (" . getEntity('c_tva') . ")" : "")
			. ($activeOnly ? " AND t.active = 1" : "") . " ORDER BY t.taux, t.code, t.rowid";
		$out = array();
		$resql = $db->query($sql);
		if (!$resql) {
			dol_syslog('emtvabe: VAT rows ' . $db->lasterror(), LOG_ERR);
			return $out;
		}
		while ($o = $db->fetch_object($resql)) {
			$out[] = array(
				'rowid' => (int) $o->rowid,
				'rate' => (float) $o->taux,
				'code' => (string) $o->code,
				'active' => (int) $o->active,
				'note' => (string) $o->note,
				'core' => $core ? (string) $o->einvoice_vatex : null,
				'empeppol' => $peppol ? (string) $o->peppol_vatex : '',
				'empeppol_category' => $peppol ? (string) $o->peppol_category : '',
			);
		}
		$db->free($resql);
		return $out;
	}

	/**
	 * @param DoliDB $db Database handler
	 * @return EmtvabeVatexResolver
	 */
	public static function resolver($db)
	{
		// When several rows share the rate and the code, the active one wins
		$rows = self::rows($db);
		usort($rows, function ($a, $b) {
			return $a['active'] - $b['active'];
		});
		return new EmtvabeVatexResolver(
			$rows,
			self::moduleMap(),
			getDolGlobalString('MAIN_INFO_SOCIETE_VAT_EXEMPTION_CODE'),
			getDolGlobalString('EMTVABE_REGIME', 'normal') === 'franchise'
		);
	}

	/**
	 * What filling the core column would change (preview).
	 *
	 * @param DoliDB $db Database handler
	 * @return array{fill:array<int,array{rowid:int,code:string,vatex:string,source:string}>,conflicts:array<int,array{rowid:int,code:string,core:string,proposed:string}>}
	 */
	public static function fillPreview($db)
	{
		if (!self::hasCoreColumn($db)) {
			return array('fill' => array(), 'conflicts' => array());
		}
		return EmtvabeVatexResolver::fillProposals(self::rows($db), self::moduleMap());
	}

	/**
	 * Fill the core column of the given rows, recomputed from the current
	 * proposals (never overwrites a filled value). Idempotent.
	 *
	 * @param DoliDB $db     Database handler
	 * @param int[]  $rowids Rows the user ticked
	 * @return int Number of rows updated, -1 on error
	 */
	public static function fillCoreColumn($db, array $rowids)
	{
		global $conf;
		$wanted = array_flip(array_map('intval', $rowids));
		$n = 0;
		$db->begin();
		foreach (self::fillPreview($db)['fill'] as $p) {
			if (!isset($wanted[$p['rowid']])) {
				continue;
			}
			$sql = "UPDATE " . MAIN_DB_PREFIX . "c_tva SET einvoice_vatex = '" . $db->escape($p['vatex']) . "'"
				. " WHERE rowid = " . (int) $p['rowid'] . " AND (einvoice_vatex IS NULL OR einvoice_vatex = '')"
				// Only the rates of the current entity, never a rate shared with another one
				. (self::columnExists($db, 'c_tva', 'entity') ? " AND entity = " . (int) $conf->entity : "");
			$resql = $db->query($sql);
			if (!$resql) {
				$db->rollback();
				dol_syslog('emtvabe: fill einvoice_vatex ' . $db->lasterror(), LOG_ERR);
				return -1;
			}
			$n += $db->affected_rows($resql) > 0 ? 1 : 0;
		}
		$db->commit();
		return $n;
	}
}
