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
 * \file    class/emtvabedeclarationservice.class.php
 * \ingroup emtvabe
 * \brief   Periodic returns of the current entity: live computation of an open
 *          period, closing with snapshot, reopening, late documents, changes
 *          after closing, adjustments, Intervat files, listings.
 *
 * Belgian rule since 2025: a return can no longer be corrected after its due
 * date; mistakes are corrected in the next return. Hence:
 * - a closed period is frozen (snapshot of every line it retained);
 * - a validated line dated in a closed period and missing from every snapshot
 *   goes to the first open period (late document);
 * - a snapshot line whose document changed or vanished is reported in the
 *   first open period, with the difference per grid to add as adjustments.
 */

dol_include_once('/emtvabe/class/emtvabereturnbuilder.class.php');
dol_include_once('/emtvabe/class/emtvabefactrepository.class.php');
dol_include_once('/emtvabe/class/emtvabeperiod.class.php');
dol_include_once('/emtvabe/class/emtvabevatnumber.class.php');
dol_include_once('/emtvabe/class/emtvabeintervatxml.class.php');
dol_include_once('/emtvabe/class/emtvabexsdvalidator.class.php');
dol_include_once('/emtvabe/class/emtvabelistingbuilder.class.php');

class EmtvabeDeclarationService
{
	const STATUS_OPEN = 0;
	const STATUS_CLOSED = 1;

	/** @var DoliDB */
	public $db;

	/** @var int */
	public $entity;

	/** @var string */
	public $error = '';

	/** @var EmtvabeFactRepository */
	public $repo;

	/**
	 * @param DoliDB   $db     Database handler
	 * @param int|null $entity Entity (current one by default)
	 */
	public function __construct($db, $entity = null)
	{
		global $conf;
		$this->db = $db;
		$this->entity = $entity === null ? (int) $conf->entity : (int) $entity;
		$this->repo = new EmtvabeFactRepository($db, $this->entity);
	}

	/**
	 * The intra-community listing always follows the periodicity of the return
	 * (a filer with monthly listings must file monthly returns).
	 *
	 * @return array{regime:string,periodicity:string,et14000:bool,regularize_rc:bool}
	 */
	public static function settings()
	{
		$p = getDolGlobalString('EMTVABE_PERIODICITY', 'Q') === 'M' ? 'M' : 'Q';
		return array(
			'regime' => getDolGlobalString('EMTVABE_REGIME', 'normal') === 'franchise' ? 'franchise' : 'normal',
			'periodicity' => $p,
			'et14000' => getDolGlobalInt('EMTVABE_ET14000') > 0,
			'regularize_rc' => getDolGlobalInt('EMTVABE_REGULARIZE_RC') > 0,
		);
	}

	/**
	 * Purchase profiles of the entity.
	 *
	 * @param bool $activeOnly Active only
	 * @return array<string,array{grid:string,pct:float,rc_rate:float|null,active:int,id:int}>
	 */
	public function profiles($activeOnly = true)
	{
		$out = array();
		$resql = $this->db->query("SELECT rowid, code, grid, deductible_pct, rc_rate, active FROM " . MAIN_DB_PREFIX . "emtvabe_profile WHERE entity = " . $this->entity
			. ($activeOnly ? " AND active = 1" : "") . " ORDER BY position, code");
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[$o->code] = array('grid' => (string) $o->grid, 'pct' => (float) $o->deductible_pct,
				'rc_rate' => $o->rc_rate === null ? null : (float) $o->rc_rate, 'active' => (int) $o->active, 'id' => (int) $o->rowid);
		}
		return $out;
	}

	/**
	 * @return EmtvabeReturnBuilder
	 */
	public function builder()
	{
		$s = self::settings();
		return new EmtvabeReturnBuilder($this->profiles(), array('et14000' => $s['et14000'], 'regularize_rc' => $s['regularize_rc'], 'franchise' => $s['regime'] === 'franchise'));
	}

	/**
	 * Declarant block of the XML files (company of the entity).
	 *
	 * @return array<string,string>
	 */
	public static function declarant()
	{
		global $mysoc;
		return array(
			'vat' => (string) ($mysoc->tva_intra ?? getDolGlobalString('MAIN_INFO_TVAINTRA')),
			'name' => (string) ($mysoc->name ?? ''),
			'street' => str_replace(array("\r\n", "\n", "\r"), ' ', (string) ($mysoc->address ?? '')),
			'zip' => (string) ($mysoc->zip ?? ''),
			'town' => (string) ($mysoc->town ?? ''),
			'country' => (string) ($mysoc->country_code ?? ''),
			'email' => getDolGlobalString('EMTVABE_DECLARANT_EMAIL', (string) ($mysoc->email ?? '')),
			'phone' => getDolGlobalString('EMTVABE_DECLARANT_PHONE', (string) ($mysoc->phone ?? '')),
		);
	}

	/**
	 * Problems of the setup that block any file.
	 *
	 * @return string[] Translation keys
	 */
	public static function setupProblems()
	{
		global $mysoc;
		$p = array();
		if (($mysoc->country_code ?? '') !== 'BE') {
			$p[] = 'EmtvabeSetupNotBelgian';
		}
		$d = self::declarant();
		if (!EmtvabeVatNumber::isValidBelgian($d['vat'])) {
			$p[] = 'EmtvabeSetupInvalidVatNumber';
		}
		return $p;
	}

	// ------------------------------------------------------------------
	// Declaration records
	// ------------------------------------------------------------------

	/**
	 * @param EmtvabePeriod $p Period
	 * @return object|null Row of llx_emtvabe_declaration
	 */
	public function getRecord(EmtvabePeriod $p)
	{
		$resql = $this->db->query("SELECT * FROM " . MAIN_DB_PREFIX . "emtvabe_declaration WHERE entity = " . $this->entity
			. " AND period_type = '" . $this->db->escape($p->type) . "' AND period_year = " . (int) $p->year . " AND period_num = " . (int) $p->num);
		$o = $resql ? $this->db->fetch_object($resql) : null;
		return $o ?: null;
	}

	/**
	 * @param int $id Declaration id
	 * @return object|null
	 */
	public function getRecordById($id)
	{
		$resql = $this->db->query("SELECT * FROM " . MAIN_DB_PREFIX . "emtvabe_declaration WHERE entity = " . $this->entity . " AND rowid = " . (int) $id);
		$o = $resql ? $this->db->fetch_object($resql) : null;
		return $o ?: null;
	}

	/**
	 * @param object $rec Row
	 * @return EmtvabePeriod
	 */
	public static function periodOf($rec)
	{
		return new EmtvabePeriod($rec->period_type, (int) $rec->period_year, (int) $rec->period_num);
	}

	/**
	 * Record of a period, created (open) when missing.
	 *
	 * @param EmtvabePeriod $p    Period
	 * @param User          $user User
	 * @return int Id, <0 on error
	 */
	public function ensureRecord(EmtvabePeriod $p, $user)
	{
		$rec = $this->getRecord($p);
		if ($rec) {
			return (int) $rec->rowid;
		}
		$due = $p->dueDate();
		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "emtvabe_declaration (entity, ref, period_type, period_year, period_num, date_start, date_end, date_due, status, datec, fk_user_author)"
			. " VALUES (" . $this->entity . ", '" . $this->db->escape('TVA-' . $p->key()) . "', '" . $this->db->escape($p->type) . "', " . (int) $p->year . ", " . (int) $p->num . ", '"
			. $p->start() . "', '" . $p->end() . "', '" . $due['date'] . "', 0, '" . $this->db->idate(dol_now()) . "', " . (int) $user->id . ")";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'emtvabe_declaration');
	}

	/**
	 * Closed returns, oldest first.
	 *
	 * @return object[]
	 */
	public function closedRecords()
	{
		$out = array();
		$resql = $this->db->query("SELECT * FROM " . MAIN_DB_PREFIX . "emtvabe_declaration WHERE entity = " . $this->entity . " AND status = " . self::STATUS_CLOSED . " ORDER BY date_start");
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * @return object|null Latest closed return
	 */
	public function latestClosed()
	{
		$all = $this->closedRecords();
		return empty($all) ? null : end($all);
	}

	/**
	 * @param string $date Y-m-d
	 * @return string Next day
	 */
	private static function nextDay($date)
	{
		return date('Y-m-d', strtotime(substr($date, 0, 10) . ' 12:00:00') + 86400);
	}

	/**
	 * Is the period the first one after the latest closed return (where late
	 * documents and changes are reported)?
	 *
	 * @param EmtvabePeriod $p Period
	 * @return bool
	 */
	public function isFirstOpen(EmtvabePeriod $p)
	{
		$last = $this->latestClosed();
		return $last !== null && self::nextDay($last->date_end) === $p->start();
	}

	/**
	 * Carry-over of negative input grids from the previous closed return.
	 *
	 * @param EmtvabePeriod $p Period
	 * @return array<string,float>
	 */
	public function carryIn(EmtvabePeriod $p)
	{
		$out = array();
		$last = $this->latestClosed();
		if ($last === null || self::nextDay($last->date_end) !== $p->start()) {
			return $out;
		}
		$resql = $this->db->query("SELECT grid, carry_out FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_grid WHERE fk_declaration = " . (int) $last->rowid . " AND carry_out > 0");
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[str_pad((string) $o->grid, 2, '0', STR_PAD_LEFT)] = (float) $o->carry_out;
		}
		return $out;
	}

	/**
	 * @param int $declId Declaration id
	 * @return object[] Adjustments
	 */
	public function adjustments($declId)
	{
		$out = array();
		if ($declId <= 0) {
			return $out;
		}
		$resql = $this->db->query("SELECT a.*, u.login FROM " . MAIN_DB_PREFIX . "emtvabe_adjustment as a LEFT JOIN " . MAIN_DB_PREFIX . "user as u ON u.rowid = a.fk_user_author"
			. " WHERE a.entity = " . $this->entity . " AND a.fk_declaration = " . (int) $declId . " ORDER BY a.rowid");
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = $o;
		}
		return $out;
	}

	/**
	 * @param object[] $adjustments Adjustments
	 * @return array<string,float> Sum per grid
	 */
	public static function adjustmentsByGrid(array $adjustments)
	{
		$out = array();
		foreach ($adjustments as $a) {
			$g = str_pad((string) $a->grid, 2, '0', STR_PAD_LEFT);
			$out[$g] = ($out[$g] ?? 0.0) + (float) $a->amount;
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Computation
	// ------------------------------------------------------------------

	/**
	 * Lines of an open period (with the late lines when it is the first open period).
	 *
	 * @param EmtvabePeriod $p Period
	 * @return EmtvabeLineFact[]
	 */
	public function factsOf(EmtvabePeriod $p)
	{
		$late = array();
		if ($this->isFirstOpen($p)) {
			foreach ($this->closedRecords() as $r) {
				$late[] = array(substr($r->date_start, 0, 10), substr($r->date_end, 0, 10));
			}
		}
		$facts = array_merge($this->repo->sales($p->start(), $p->end(), $late), $this->repo->purchases($p->start(), $p->end(), $late));
		foreach ($facts as $f) {
			$f->late = !$p->contains($f->docDate);
		}
		return $facts;
	}

	/**
	 * Full return of a period: live for an open period, from the snapshot for
	 * a closed one.
	 *
	 * @param EmtvabePeriod $p Period
	 * @return array<string,mixed>
	 */
	public function compute(EmtvabePeriod $p)
	{
		$rec = $this->getRecord($p);
		$declId = $rec ? (int) $rec->rowid : 0;
		$adjustments = $this->adjustments($declId);
		$out = array('period' => $p, 'record' => $rec, 'adjustments' => $adjustments, 'changes' => array(), 'excluded' => array(), 'notices' => array());
		if ($rec && (int) $rec->status === self::STATUS_CLOSED) {
			return $out + $this->computeClosed($rec);
		}
		$carryIn = $this->carryIn($p);
		$b = $this->builder();
		$r = $b->build($this->factsOf($p), self::adjustmentsByGrid($adjustments), $carryIn);
		$out += $r;
		$out['closed'] = false;
		$out['carry_in'] = $carryIn;
		foreach (self::setupProblems() as $k) {
			$out['blocking'][] = array('key' => $k);
		}
		if (self::settings()['regime'] === 'franchise') {
			$out['blocking'][] = array('key' => 'EmtvabeFranchiseNoReturn');
		}
		if ($this->isFirstOpen($p)) {
			$out['changes'] = $this->changedLines();
		}
		$out['excluded'] = $this->repo->excludedDocuments($p->start(), $p->end());
		$situations = 0;
		foreach ($r['items'] as $it) {
			if ($it['fact']->direction === EmtvabeLineFact::SALE && (int) $it['fact']->docType === 5) {
				$situations++;
			}
		}
		if ($situations > 0) {
			$out['notices'][] = 'EmtvabeNoticeSituationInvoices';
		}
		foreach (array('TAX_MODE_SELL_SERVICE', 'TAX_MODE_BUY_SERVICE') as $c) {
			if (getDolGlobalString($c, 'payment') === 'payment') {
				$out['notices'][] = 'EmtvabeNoticeCoreTaxMode';
				break;
			}
		}
		return $out;
	}

	/**
	 * Closed return read back from the snapshot.
	 *
	 * @param object $rec Record
	 * @return array<string,mixed>
	 */
	private function computeClosed($rec)
	{
		$grids = array();
		$carryOut = array();
		$carryIn = array();
		$resql = $this->db->query("SELECT grid, amount_final, carry_in, carry_out FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_grid WHERE fk_declaration = " . (int) $rec->rowid);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$g = str_pad((string) $o->grid, 2, '0', STR_PAD_LEFT);
			if (abs((float) $o->amount_final) >= 0.005 || $g === '71' || $g === '72') {
				$grids[$g] = round((float) $o->amount_final, 2);
			}
			if ((float) $o->carry_out > 0) {
				$carryOut[$g] = (float) $o->carry_out;
			}
			if ((float) $o->carry_in > 0) {
				$carryIn[$g] = (float) $o->carry_in;
			}
		}
		$rows = array();
		$resql = $this->db->query("SELECT l.*, s.nom as socname FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line as l LEFT JOIN " . MAIN_DB_PREFIX . "societe as s ON s.rowid = l.fk_soc"
			. " WHERE l.fk_declaration = " . (int) $rec->rowid . " ORDER BY l.doc_date, l.fk_source, l.fk_source_line, l.rowid");
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$rows[] = $o;
		}
		$grids = EmtvabeCalculator::sortGrids($grids);
		return array('closed' => true, 'items' => array(), 'snapshot' => $rows, 'blocking' => array(), 'warnings' => array(),
			'checks' => EmtvabeCalculator::checks($grids), 'carry_in' => $carryIn,
			'result' => array('grids' => $grids, 'carry_out' => $carryOut, 'computed' => array(), 'xx' => 0, 'yy' => 0, 'errors' => array()));
	}

	/**
	 * Snapshot lines of closed returns whose document changed or vanished.
	 *
	 * @return array<int,array<string,mixed>> source_type, line, doc_ref, decl_ref, reason, delta (grid => amount)
	 */
	public function changedLines()
	{
		$snap = array();
		$sql = "SELECT l.source_type, l.fk_source, l.fk_source_line, l.doc_ref, l.grid, l.amount, l.line_hash, l.operation_code, l.fk_soc, d.ref as decl_ref, d.rowid as decl_id,"
			. " d.period_type, d.period_year, d.period_num, d.engine_version"
			. " FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line as l INNER JOIN " . MAIN_DB_PREFIX . "emtvabe_declaration as d ON d.rowid = l.fk_declaration"
			. " WHERE d.entity = " . $this->entity . " AND d.status = " . self::STATUS_CLOSED;
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$k = $o->source_type . ':' . (int) $o->fk_source_line;
			if (!isset($snap[$k])) {
				$snap[$k] = array('source_type' => $o->source_type, 'doc_id' => (int) $o->fk_source, 'line' => (int) $o->fk_source_line, 'doc_ref' => $o->doc_ref,
					'decl_ref' => $o->decl_ref, 'decl_id' => (int) $o->decl_id, 'hash' => $o->line_hash, 'postings' => array(),
					'old_code' => (string) $o->operation_code, 'soc_id' => (int) $o->fk_soc, 'engine' => (string) $o->engine_version,
					'decl_period' => new EmtvabePeriod($o->period_type, (int) $o->period_year, (int) $o->period_num));
			}
			if ((string) $o->grid !== '') {
				$g = str_pad((string) $o->grid, 2, '0', STR_PAD_LEFT);
				$snap[$k]['postings'][$g] = ($snap[$k]['postings'][$g] ?? 0.0) + (float) $o->amount;
			}
		}
		if (empty($snap)) {
			return array();
		}
		$ids = array('facture' => array(), 'facture_fourn' => array());
		foreach ($snap as $s) {
			$ids[$s['source_type']][] = $s['line'];
		}
		$current = array();
		$b = $this->builder();
		$facts = array_merge(
			empty($ids['facture']) ? array() : $this->repo->sales('', '', array(), $ids['facture']),
			empty($ids['facture_fourn']) ? array() : $this->repo->purchases('', '', array(), $ids['facture_fourn'])
		);
		foreach ($facts as $f) {
			$it = $b->item($f);
			$current[$f->sourceType . ':' . $f->lineId] = $it;
		}
		$out = array();
		foreach ($snap as $k => $s) {
			$new = array();
			$reason = 'EmtvabeChangeMissing';
			$item = null;
			if (isset($current[$k])) {
				$item = $current[$k];
				if ($item['fact']->hash($item['code']) === $s['hash']) {
					continue;
				}
				// Closed with the 1.0 rules, document unchanged, and the 1.0 rules
				// still give the code filed: only the rules changed. A filed
				// return stays as filed (a user reclassification is still reported).
				if (version_compare($s['engine'] !== '' ? $s['engine'] : '1.0', '1.1', '<') && $item['fact']->hash($s['old_code']) === $s['hash']
					&& $this->legacyCode($item['fact'], $b) === $s['old_code']) {
					continue;
				}
				$reason = 'EmtvabeChangeModified';
				foreach ($item['postings'] as $p) {
					$g = str_pad((string) $p['grid'], 2, '0', STR_PAD_LEFT);
					$new[$g] = ($new[$g] ?? 0.0) + (float) $p['amount'];
				}
			}
			$delta = array();
			foreach (array_unique(array_merge(array_keys($new), array_keys($s['postings']))) as $g) {
				$g = str_pad((string) $g, 2, '0', STR_PAD_LEFT);
				$d = round(($new[$g] ?? 0.0) - ($s['postings'][$g] ?? 0.0), 2);
				if (abs($d) >= 0.005) {
					$delta[$g] = $d;
				}
			}
			$out[] = $s + array('reason' => $reason, 'delta' => EmtvabeCalculator::sortGrids($delta), 'item' => $item);
		}
		return $out;
	}

	/**
	 * Turn the reported changes into adjustments of the first open period and
	 * bring the snapshots up to date.
	 *
	 * @param EmtvabePeriod $p    First open period
	 * @param User          $user User
	 * @return int Number of lines regularised, <0 on error
	 */
	public function applyChanges(EmtvabePeriod $p, $user)
	{
		if (!$this->isFirstOpen($p)) {
			$this->error = 'EmtvabeErrorNotFirstOpen';
			return -1;
		}
		$changes = $this->changedLines();
		if (empty($changes)) {
			return 0;
		}
		$this->db->begin();
		$declId = $this->ensureRecord($p, $user);
		if ($declId <= 0) {
			$this->db->rollback();
			return -1;
		}
		$n = 0;
		$ico = array();
		foreach ($changes as $c) {
			foreach ($this->icoCorrections($c) as $x) {
				$ico[] = $x;
			}
			foreach (EmtvabeCalculator::regularization($c['delta'], $c['old_code']) as $g => $amount) {
				$label = $GLOBALS['langs']->transnoentities('EmtvabeAdjustChangeLabel', $c['doc_ref'], $c['decl_ref']);
				if ($this->insertAdjustment($declId, (string) $g, (float) $amount, $label, $user, (int) $c['decl_id']) < 0) {
					$this->db->rollback();
					return -1;
				}
			}
			$this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line WHERE fk_declaration = " . (int) $c['decl_id']
				. " AND source_type = '" . $this->db->escape($c['source_type']) . "' AND fk_source_line = " . (int) $c['line']);
			if ($c['item'] !== null && !$this->insertSnapshotItem($c['decl_id'], $c['item'], 1)) {
				$this->db->rollback();
				return -1;
			}
			$n++;
		}
		$this->logEvent($declId, 'REGULARIZE', $n . ' line(s)', $user, array('lines' => array_map(function ($c) {
			return $c['source_type'] . ':' . $c['line'];
		}, $changes), 'ico' => $ico));
		$this->db->commit();
		return $n;
	}

	/**
	 * Lines of the intra-community listing that correct the listing of the
	 * closed period when an intra-community sale changed after closing.
	 *
	 * @param array<string,mixed> $c Change (see changedLines())
	 * @return array<int,array<string,mixed>> country, number, code, amount, correcting (period key), socid, soc, source_decl
	 */
	private function icoCorrections(array $c)
	{
		if ($c['source_type'] !== 'facture') {
			return array();
		}
		$letters = EmtvabeListingBuilder::ICO_LETTERS;
		$out = array();
		$oldLetter = $letters[$c['old_code']] ?? null;
		if ($oldLetter !== null) {
			$old = ($c['postings']['44'] ?? 0) + ($c['postings']['46'] ?? 0) - ($c['postings']['48'] ?? 0);
			$resql = $this->db->query("SELECT s.nom, s.tva_intra, co.code as country FROM " . MAIN_DB_PREFIX . "societe as s LEFT JOIN " . MAIN_DB_PREFIX . "c_country as co ON co.rowid = s.fk_pays WHERE s.rowid = " . (int) $c['soc_id']);
			$o = $resql ? $this->db->fetch_object($resql) : null;
			$sp = EmtvabeVatNumber::split($o ? $o->tva_intra : '', $o ? $o->country : '');
			if ($sp['number'] !== '' && abs($old) >= 0.005) {
				$out[] = array('country' => $sp['prefix'], 'number' => $sp['number'], 'code' => $oldLetter, 'amount' => -round($old, 2),
					'correcting' => $c['decl_period']->key(), 'socid' => (int) $c['soc_id'], 'soc' => $o ? (string) $o->nom : '', 'source_decl' => (int) $c['decl_id']);
			}
		}
		if ($c['item'] !== null && isset($letters[$c['item']['code']])) {
			$f = $c['item']['fact'];
			$sp = EmtvabeVatNumber::split($f->vatNumber, $f->countryCode);
			if ($sp['number'] !== '') {
				$out[] = array('country' => $sp['prefix'], 'number' => $sp['number'], 'code' => $letters[$c['item']['code']], 'amount' => round((float) $f->totalHt, 2),
					'correcting' => $c['decl_period']->key(), 'socid' => $f->socId, 'soc' => $f->socName, 'source_decl' => (int) $c['decl_id']);
			}
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Adjustments, journal
	// ------------------------------------------------------------------

	/**
	 * @param int    $declId       Declaration
	 * @param string $grid         Grid
	 * @param float  $amount       Signed amount
	 * @param string $label        Reason
	 * @param User   $user         User
	 * @param int    $sourceDeclId Closed return regularised by this adjustment (0 = manual)
	 * @return int
	 */
	private function insertAdjustment($declId, $grid, $amount, $label, $user, $sourceDeclId = 0)
	{
		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "emtvabe_adjustment (entity, fk_declaration, grid, amount, label, fk_declaration_source, fk_user_author, datec) VALUES ("
			. $this->entity . ", " . (int) $declId . ", '" . $this->db->escape(str_pad($grid, 2, '0', STR_PAD_LEFT)) . "', " . (float) $amount . ", '"
			. $this->db->escape(dol_trunc($label, 250, 'right', 'UTF-8', 1)) . "', " . ($sourceDeclId > 0 ? (int) $sourceDeclId : 'NULL') . ", " . (int) $user->id . ", '" . $this->db->idate(dol_now()) . "')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'emtvabe_adjustment');
	}

	/**
	 * Add a manual adjustment to an open period.
	 *
	 * @param EmtvabePeriod $p      Period
	 * @param string        $grid   Grid
	 * @param float         $amount Signed amount
	 * @param string        $label  Reason (mandatory)
	 * @param User          $user   User
	 * @return int Id, <0 on error
	 */
	public function addAdjustment(EmtvabePeriod $p, $grid, $amount, $label, $user)
	{
		$grid = str_pad(preg_replace('/\D/', '', (string) $grid), 2, '0', STR_PAD_LEFT);
		if (!in_array($grid, EmtvabeGridMapper::GRIDS, true) || in_array($grid, array('71', '72'), true)) {
			$this->error = 'EmtvabeErrorBadGrid';
			return -1;
		}
		if (trim($label) === '' || abs((float) $amount) < 0.005) {
			$this->error = 'EmtvabeErrorAdjustmentIncomplete';
			return -1;
		}
		$rec = $this->getRecord($p);
		if ($rec && (int) $rec->status === self::STATUS_CLOSED) {
			$this->error = 'EmtvabeErrorPeriodClosed';
			return -1;
		}
		$declId = $this->ensureRecord($p, $user);
		if ($declId <= 0) {
			return -1;
		}
		$id = $this->insertAdjustment($declId, $grid, (float) $amount, $label, $user);
		if ($id > 0) {
			$this->logEvent($declId, 'ADJUST_ADD', $grid . ' ' . price2num($amount, 'MT') . ' ' . $label, $user);
		}
		return $id;
	}

	/**
	 * @param EmtvabePeriod $p    Period
	 * @param int           $id   Adjustment id
	 * @param User          $user User
	 * @return int
	 */
	public function deleteAdjustment(EmtvabePeriod $p, $id, $user)
	{
		$rec = $this->getRecord($p);
		if (!$rec || (int) $rec->status === self::STATUS_CLOSED) {
			$this->error = 'EmtvabeErrorPeriodClosed';
			return -1;
		}
		$resql = $this->db->query("SELECT grid, amount, label, fk_declaration_source FROM " . MAIN_DB_PREFIX . "emtvabe_adjustment WHERE rowid = " . (int) $id . " AND fk_declaration = " . (int) $rec->rowid);
		$o = $resql ? $this->db->fetch_object($resql) : null;
		if (!$o) {
			return 0;
		}
		if (!empty($o->fk_declaration_source)) {
			// The snapshot of the closed return was brought up to date: deleting
			// this difference alone would lose it. Reopen that return instead.
			$this->error = 'EmtvabeErrorRegularizationAdjustment';
			return -1;
		}
		$this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "emtvabe_adjustment WHERE rowid = " . (int) $id);
		$this->logEvent((int) $rec->rowid, 'ADJUST_DEL', $o->grid . ' ' . price2num($o->amount, 'MT') . ' ' . $o->label, $user);
		return 1;
	}

	/**
	 * @param int                 $declId Declaration (0 = none)
	 * @param string              $code   Event code
	 * @param string              $label  Label
	 * @param User                $user   User
	 * @param array<string,mixed> $data   Data
	 * @return void
	 */
	public function logEvent($declId, $code, $label, $user, array $data = array())
	{
		$this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "emtvabe_event (entity, fk_declaration, code, label, fk_user, datec, data) VALUES ("
			. $this->entity . ", " . ($declId > 0 ? (int) $declId : 'NULL') . ", '" . $this->db->escape($code) . "', '" . $this->db->escape(dol_trunc($label, 250, 'right', 'UTF-8', 1)) . "', "
			. (int) (is_object($user) ? $user->id : 0) . ", '" . $this->db->idate(dol_now()) . "', " . (empty($data) ? 'NULL' : "'" . $this->db->escape(json_encode($data)) . "'") . ")");
	}

	/**
	 * @param int $declId Declaration (0 = events without declaration)
	 * @return object[]
	 */
	public function events($declId)
	{
		$out = array();
		$resql = $this->db->query("SELECT e.*, u.login FROM " . MAIN_DB_PREFIX . "emtvabe_event as e LEFT JOIN " . MAIN_DB_PREFIX . "user as u ON u.rowid = e.fk_user"
			. " WHERE e.entity = " . $this->entity . " AND e.fk_declaration " . ($declId > 0 ? "= " . (int) $declId : "IS NULL") . " ORDER BY e.rowid DESC");
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = $o;
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Closing and reopening
	// ------------------------------------------------------------------

	/**
	 * @param int                 $declId Declaration
	 * @param array<string,mixed> $item   Item of EmtvabeReturnBuilder
	 * @param int                 $regularized 1 when rewritten after a change
	 * @return bool
	 */
	private function insertSnapshotItem($declId, array $item, $regularized = 0)
	{
		$f = $item['fact'];
		$postings = $item['postings'];
		if (empty($postings)) {
			$postings = array(array('grid' => '', 'amount' => 0));
		}
		foreach ($postings as $p) {
			$sql = "INSERT INTO " . MAIN_DB_PREFIX . "emtvabe_declaration_line (fk_declaration, source_type, fk_source, fk_source_line, doc_ref, doc_date, fk_soc, operation_code, grid, amount, late, rule_trace, line_hash, regularized) VALUES ("
				. (int) $declId . ", '" . $this->db->escape($f->sourceType) . "', " . (int) $f->docId . ", " . (int) $f->lineId . ", '" . $this->db->escape(dol_trunc($f->docRef, 120, 'right', 'UTF-8', 1)) . "', "
				. ($f->docDate !== '' ? "'" . $this->db->escape($f->docDate) . "'" : 'NULL') . ", " . (int) $f->socId . ", '" . $this->db->escape($item['code']) . "', "
				. ($p['grid'] === '' ? "''" : "'" . $this->db->escape(str_pad((string) $p['grid'], 2, '0', STR_PAD_LEFT)) . "'") . ", " . (float) $p['amount'] . ", " . ($f->late ? 1 : 0) . ", '"
				. $this->db->escape($item['trace']) . "', '" . $this->db->escape($f->hash($item['code'])) . "', " . (int) $regularized . ")";
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				return false;
			}
		}
		return true;
	}

	/**
	 * Can the period be closed? Returns a translation key of the reason, '' if yes.
	 *
	 * @param EmtvabePeriod        $p        Period
	 * @param array<string,mixed>  $computed Result of compute()
	 * @param string               $today    Y-m-d
	 * @return string
	 */
	public function closeRefusal(EmtvabePeriod $p, array $computed, $today)
	{
		if (!empty($computed['closed'])) {
			return 'EmtvabeErrorPeriodClosed';
		}
		if (!$p->isOver($today)) {
			return 'EmtvabeErrorPeriodNotOver';
		}
		if (!empty($computed['blocking'])) {
			return 'EmtvabeErrorBlockingAlerts';
		}
		if (!empty($computed['changes'])) {
			return 'EmtvabeErrorPendingChanges';
		}
		$last = $this->latestClosed();
		if ($last !== null) {
			if ($last->date_start > $p->start()) {
				return 'EmtvabeErrorLaterPeriodClosed';
			}
			if (self::nextDay($last->date_end) !== $p->start()) {
				return 'EmtvabeErrorNotContiguous';
			}
		}
		return '';
	}

	/**
	 * Close (freeze) a period once its return was filed.
	 *
	 * @param EmtvabePeriod $p           Period
	 * @param User          $user        User
	 * @param string        $intervatRef Reference of the Intervat receipt (optional)
	 * @param string        $today       Y-m-d (tests)
	 * @return int 1 OK, <0 error ($this->error = translation key or SQL error)
	 */
	public function close(EmtvabePeriod $p, $user, $intervatRef = '', $today = '')
	{
		$today = $today !== '' ? $today : dol_print_date(dol_now(), '%Y-%m-%d');
		$c = $this->compute($p);
		$refusal = $this->closeRefusal($p, $c, $today);
		if ($refusal !== '') {
			$this->error = $refusal;
			return -1;
		}
		$this->db->begin();
		$declId = $this->ensureRecord($p, $user);
		if ($declId <= 0) {
			$this->db->rollback();
			return -1;
		}
		$adjust = self::adjustmentsByGrid($c['adjustments']);
		$grids = $c['result']['grids'];
		$all = array_unique(array_merge(array_keys($grids), array_keys($c['result']['computed']), array_keys($adjust), array_keys($c['carry_in']), array_keys($c['result']['carry_out'])));
		foreach ($all as $g) {
			$g = str_pad((string) $g, 2, '0', STR_PAD_LEFT);
			$sql = "INSERT INTO " . MAIN_DB_PREFIX . "emtvabe_declaration_grid (fk_declaration, grid, amount_computed, amount_adjust, carry_in, carry_out, amount_final) VALUES ("
				. $declId . ", '" . $g . "', " . (float) ($c['result']['computed'][$g] ?? 0) . ", " . (float) ($adjust[$g] ?? 0) . ", " . (float) ($c['carry_in'][$g] ?? 0) . ", "
				. (float) ($c['result']['carry_out'][$g] ?? 0) . ", " . (float) ($grids[$g] ?? 0) . ")";
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				$this->db->rollback();
				return -1;
			}
		}
		foreach ($c['items'] as $it) {
			if (!$this->insertSnapshotItem($declId, $it)) {
				$this->db->rollback();
				return -1;
			}
		}
		$sql = "UPDATE " . MAIN_DB_PREFIX . "emtvabe_declaration SET status = " . self::STATUS_CLOSED . ", engine_version = '" . EmtvabeClassifier::ENGINE_VERSION . "', date_closed = '"
			. $this->db->idate(dol_now()) . "', fk_user_closed = " . (int) $user->id
			. ($intervatRef !== '' ? ", intervat_ref = '" . $this->db->escape(dol_trunc($intervatRef, 30, 'right', 'UTF-8', 1)) . "'" : "") . " WHERE rowid = " . $declId;
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$balance = isset($grids['71']) ? '71 = ' . price2num($grids['71'], 'MT') : '72 = ' . price2num($grids['72'] ?? 0, 'MT');
		$this->logEvent($declId, 'CLOSE', $balance . ($intervatRef !== '' ? ' — ' . $intervatRef : ''), $user, array('grids' => $grids, 'lines' => count($c['items'])));
		$this->db->commit();
		return 1;
	}

	/**
	 * Reopen the latest closed period (its snapshot is dropped).
	 *
	 * @param EmtvabePeriod $p      Period
	 * @param User          $user   User
	 * @param string        $reason Reason (mandatory)
	 * @return int
	 */
	public function reopen(EmtvabePeriod $p, $user, $reason, $today = '')
	{
		$today = $today !== '' ? $today : dol_print_date(dol_now(), '%Y-%m-%d');
		$rec = $this->getRecord($p);
		$last = $this->latestClosed();
		if (!$rec || (int) $rec->status !== self::STATUS_CLOSED) {
			$this->error = 'EmtvabeErrorNotClosed';
			return -1;
		}
		if ((int) $last->rowid !== (int) $rec->rowid) {
			$this->error = 'EmtvabeErrorNotLatestClosed';
			return -1;
		}
		if (trim($reason) === '') {
			$this->error = 'EmtvabeErrorReasonMandatory';
			return -1;
		}
		// After the due date a filed return can no longer be replaced: the
		// differences must go to the next return. Only an administrator may
		// still reopen (e.g. a period closed by mistake, never filed).
		if (!empty($rec->date_due) && substr((string) $rec->date_due, 0, 10) < $today && empty($user->admin)) {
			$this->error = 'EmtvabeErrorReopenAfterDue';
			return -1;
		}
		$this->db->begin();
		// Differences of this return carried to the next period are recomputed
		// once it is reopened: drop them.
		$ok = $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "emtvabe_adjustment WHERE entity = " . $this->entity . " AND fk_declaration_source = " . (int) $rec->rowid)
			&& $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line WHERE fk_declaration = " . (int) $rec->rowid)
			&& $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_grid WHERE fk_declaration = " . (int) $rec->rowid)
			&& $this->db->query("UPDATE " . MAIN_DB_PREFIX . "emtvabe_declaration SET status = " . self::STATUS_OPEN . ", date_closed = NULL, fk_user_closed = NULL WHERE rowid = " . (int) $rec->rowid);
		if (!$ok) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->logEvent((int) $rec->rowid, 'REOPEN', $reason, $user);
		$this->db->commit();
		return 1;
	}

	/**
	 * Save options of the return (restitution, nil client listing, Intervat reference).
	 *
	 * @param EmtvabePeriod       $p    Period
	 * @param array<string,mixed> $opt  ask_restitution, client_listing_nihil, intervat_ref, note
	 * @param User                $user User
	 * @return int
	 */
	public function saveOptions(EmtvabePeriod $p, array $opt, $user)
	{
		$declId = $this->ensureRecord($p, $user);
		if ($declId <= 0) {
			return -1;
		}
		$set = array();
		foreach (array('ask_restitution', 'client_listing_nihil') as $k) {
			if (array_key_exists($k, $opt)) {
				$set[] = $k . ' = ' . (!empty($opt[$k]) ? 1 : 0);
			}
		}
		if (array_key_exists('intervat_ref', $opt)) {
			$set[] = "intervat_ref = " . ($opt['intervat_ref'] === '' ? 'NULL' : "'" . $this->db->escape(dol_trunc((string) $opt['intervat_ref'], 30, 'right', 'UTF-8', 1)) . "'");
		}
		if (array_key_exists('note', $opt)) {
			$set[] = "note = '" . $this->db->escape((string) $opt['note']) . "'";
		}
		if (empty($set)) {
			return 1;
		}
		return $this->db->query("UPDATE " . MAIN_DB_PREFIX . "emtvabe_declaration SET " . implode(', ', $set) . " WHERE rowid = " . $declId) ? 1 : -1;
	}

	// ------------------------------------------------------------------
	// Files
	// ------------------------------------------------------------------

	/**
	 * Directory of the archived XML files of the entity.
	 *
	 * Deliberately outside the documents directory of the module
	 * (DOL_DATA_ROOT/emtvabe): what is under that directory is served by
	 * document.php to any holder of the "read" right, while producing a file
	 * needs "prepare". Nothing serves this directory over HTTP.
	 *
	 * @return string
	 */
	public function outputDir()
	{
		return self::privateDir($this->entity);
	}

	/**
	 * @param int $entity Entity
	 * @return string Private archive directory of an entity
	 */
	public static function privateDir($entity)
	{
		return DOL_DATA_ROOT . ((int) $entity > 1 ? '/' . (int) $entity : '') . '/emtvabe_private';
	}

	/**
	 * Store a generated file and its fingerprint.
	 *
	 * @param string $sub     Sub directory
	 * @param string $name    File name
	 * @param string $content Content
	 * @return string sha256
	 */
	private function store($sub, $name, $content)
	{
		$dir = $this->outputDir() . '/' . $sub;
		dol_mkdir($dir);
		@file_put_contents($dir . '/' . $name, $content);
		return hash('sha256', $content);
	}

	/**
	 * Intervat XML of the periodic return, validated against the XSD.
	 *
	 * @param EmtvabePeriod $p    Period
	 * @param User          $user User
	 * @return array{xml:string,filename:string,errors:string[]}
	 */
	public function vatReturnXml(EmtvabePeriod $p, $user)
	{
		$c = $this->compute($p);
		if (!empty($c['blocking'])) {
			return array('xml' => '', 'filename' => '', 'errors' => array('EmtvabeErrorBlockingAlerts'));
		}
		$rec = $this->getRecord($p);
		$d = self::declarant();
		$isLastOfYear = ($p->type === 'M' && $p->num === 12) || ($p->type === 'Q' && $p->num === 4);
		$replaced = '';
		if ($rec && !empty($rec->intervat_ref)) {
			foreach ($this->events((int) $rec->rowid) as $e) {
				if ($e->code === 'REOPEN') {
					$replaced = (string) $rec->intervat_ref; // reopened after filing: replacement return
					break;
				}
			}
		}
		$xml = EmtvabeIntervatXml::vatReturn($d, $p, $c['result']['grids'], array(
			'replaced' => $replaced,
			'reference' => str_replace('-', '', $p->key()),
			'restitution' => $rec && !empty($rec->ask_restitution) && isset($c['result']['grids']['72']),
			'client_listing_nihil' => $rec && !empty($rec->client_listing_nihil) && $isLastOfYear,
		));
		$errors = EmtvabeXsdValidator::validate($xml, 'TVA');
		$name = EmtvabeIntervatXml::fileName('TVA', $d['vat'], $p->key());
		if (empty($errors)) {
			$declId = $this->ensureRecord($p, $user);
			$sha = $this->store('declarations', $name, $xml);
			$this->db->query("UPDATE " . MAIN_DB_PREFIX . "emtvabe_declaration SET xml_filename = '" . $this->db->escape($name) . "', xml_sha256 = '" . $sha . "' WHERE rowid = " . (int) $declId);
			$this->logEvent($declId, 'XML', $name . ' sha256 ' . $sha, $user, array('grids' => $c['result']['grids']));
		}
		return array('xml' => $xml, 'filename' => $name, 'errors' => $errors);
	}

	/**
	 * Intra-community listing of a period: the same sale lines as the return
	 * (snapshot once closed, late lines included), plus the corrections of
	 * listings already filed that come from changes after closing.
	 *
	 * @param EmtvabePeriod $p Period of the return
	 * @return array{lines:array<int,array<string,mixed>>,errors:array<int,array<string,mixed>>,total:float,pending:int}
	 */
	public function intraListing(EmtvabePeriod $p)
	{
		$b = $this->builder();
		$rec = $this->getRecord($p);
		if ($rec && (int) $rec->status === self::STATUS_CLOSED) {
			$ids = array();
			$late = array();
			$resql = $this->db->query("SELECT DISTINCT fk_source_line, late FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line WHERE fk_declaration = " . (int) $rec->rowid . " AND source_type = 'facture'");
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$ids[] = (int) $o->fk_source_line;
				$late[(int) $o->fk_source_line] = (int) $o->late;
			}
			$facts = empty($ids) ? array() : $this->repo->sales('', '', array(), $ids);
			foreach ($facts as $f) {
				$f->late = !empty($late[$f->lineId]);
			}
		} else {
			$facts = array_filter($this->factsOf($p), function ($f) {
				return $f->direction === EmtvabeLineFact::SALE;
			});
		}
		$items = array();
		foreach ($facts as $f) {
			$it = $b->item($f);
			$items[] = array('fact' => $f, 'code' => $it['code']);
		}
		$extra = array();
		if ($rec) {
			$closed = array();
			foreach ($this->closedRecords() as $r) {
				$closed[(int) $r->rowid] = true;
			}
			$lastReopen = array();
			$resql = $this->db->query("SELECT fk_declaration, MAX(rowid) as last FROM " . MAIN_DB_PREFIX . "emtvabe_event WHERE entity = " . $this->entity . " AND code = 'REOPEN' GROUP BY fk_declaration");
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$lastReopen[(int) $o->fk_declaration] = (int) $o->last;
			}
			foreach ($this->events((int) $rec->rowid) as $e) {
				if ($e->code !== 'REGULARIZE' || empty($e->data)) {
					continue;
				}
				$data = json_decode((string) $e->data, true);
				foreach ((array) ($data['ico'] ?? array()) as $x) {
					$src = (int) ($x['source_decl'] ?? 0);
					if (!isset($closed[$src]) || (int) $e->rowid < ($lastReopen[$src] ?? 0)) {
						continue; // the corrected return was reopened since: recomputed
					}
					$x['correcting'] = EmtvabePeriod::fromKey((string) $x['correcting']);
					$extra[] = $x;
				}
			}
		}
		$r = EmtvabeListingBuilder::intra($items, $p, $extra);
		$r['pending'] = ($rec && (int) $rec->status === self::STATUS_CLOSED) || !$this->isFirstOpen($p) ? 0 : count(array_filter($this->changedLines(), function ($c) {
			return $c['source_type'] === 'facture';
		}));
		return $r;
	}

	/**
	 * Classified sale lines of a calendar year (client listing).
	 *
	 * @param int $year Year
	 * @return array<int,array{fact:EmtvabeLineFact,code:string}>
	 */
	public function yearItems($year)
	{
		$b = $this->builder();
		$this->repo->snapshotFilter = false;
		$facts = $this->repo->sales(sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year));
		$this->repo->snapshotFilter = true;
		$out = array();
		foreach ($facts as $f) {
			$it = $b->item($f);
			$out[] = array('fact' => $f, 'code' => $it['code']);
		}
		return $out;
	}

	/**
	 * Store a listing file and log it.
	 *
	 * @param string $kind ICO or LK
	 * @param string $name File name
	 * @param string $xml  XML
	 * @param User   $user User
	 * @return void
	 */
	public function storeListing($kind, $name, $xml, $user)
	{
		$sha = $this->store($kind === 'ICO' ? 'intracom' : 'clientlisting', $name, $xml);
		$this->logEvent(0, 'XML_' . $kind, $name . ' sha256 ' . $sha, $user);
	}

	/**
	 * Code the 1.0 rules give a line: one classification forced on the line or
	 * the invoice for every line (line first), no inheritance by a credit
	 * note, VAT code read as such (no VATEX).
	 *
	 * @param EmtvabeLineFact      $f Line
	 * @param EmtvabeReturnBuilder $b Builder
	 * @return string
	 */
	public function legacyCode(EmtvabeLineFact $f, EmtvabeReturnBuilder $b)
	{
		$old = clone $f;
		$old->override = $f->override !== '' ? $f->override : ($f->docOverrideInherited ? '' : $f->docOverride);
		$old->docOverride = '';
		$old->docOverrideInherited = false;
		$old->vatIntent = null;
		return $b->item($old)['code'];
	}

	/**
	 * Customer invoices not in a closed return whose classification differs
	 * between the 1.0 and the 1.1 rules (default of the document on taxed
	 * lines, incompatible VAT code, credit note inheriting a default).
	 *
	 * @param int $limit Maximum number of documents
	 * @return array<int,array{type:string,id:int,ref:string,op:string}>
	 */
	public function scopeChangeDocuments($limit = 50)
	{
		$sql = "SELECT DISTINCT f.rowid, f.ref, COALESCE(NULLIF(e.emtvabe_operation, ''), se.emtvabe_operation) as op FROM " . MAIN_DB_PREFIX . "facture as f"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture_extrafields as e ON e.fk_object = f.rowid"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture_extrafields as se ON se.fk_object = f.fk_facture_source AND f.type = 2"
			. " WHERE f.entity = " . $this->entity . " AND f.fk_statut IN (1,2)"
			. " AND ((e.emtvabe_operation IS NOT NULL AND e.emtvabe_operation <> '') OR (se.emtvabe_operation IS NOT NULL AND se.emtvabe_operation <> ''))"
			. " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line as sl INNER JOIN " . MAIN_DB_PREFIX . "emtvabe_declaration as sd ON sd.rowid = sl.fk_declaration"
			. " WHERE sd.entity = " . $this->entity . " AND sd.status = " . self::STATUS_CLOSED . " AND sl.source_type = 'facture' AND sl.fk_source = f.rowid)"
			. " ORDER BY f.rowid DESC";
		$resql = $this->db->query($sql . $this->db->plimit(500));
		$docs = array();
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$docs[] = $o;
		}
		$b = $this->builder();
		$out = array();
		foreach ($docs as $o) {
			foreach ($this->repo->sales('', '', array(), null, (int) $o->rowid) as $f) {
				if ($b->item($f)['code'] !== $this->legacyCode($f, $b)) {
					$out[] = array('type' => 'facture', 'id' => (int) $o->rowid, 'ref' => (string) $o->ref, 'op' => (string) $o->op);
					break;
				}
			}
			if (count($out) >= $limit) {
				break;
			}
		}
		return $out;
	}
}
