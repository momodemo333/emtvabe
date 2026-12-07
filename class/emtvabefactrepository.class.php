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
 * \file    class/emtvabefactrepository.class.php
 * \ingroup emtvabe
 * \brief   Reads validated customer and supplier invoices of the current
 *          entity and turns their lines into EmtvabeLineFact. Only this class
 *          knows the Dolibarr tables.
 *
 * Rules (same filters as the core VAT reports): status validated or paid
 * (1, 2); types standard, replacement, credit note, deposit, situation;
 * amounts in the company currency; date = invoice date (VAT due when the
 * invoice is issued, Belgian practice). A replaced invoice is closed with
 * status 3 by Dolibarr and drops out by itself.
 */

dol_include_once('/emtvabe/class/emtvabelinefact.class.php');

class EmtvabeFactRepository
{
	/** @var DoliDB */
	private $db;

	/** @var int */
	private $entity;

	/** @var bool Leave out lines kept in the snapshot of a closed return */
	public $snapshotFilter = true;

	/**
	 * @param DoliDB $db     Database handler
	 * @param int    $entity Entity
	 */
	public function __construct($db, $entity)
	{
		$this->db = $db;
		$this->entity = (int) $entity;
	}

	/** @var EmtvabeVatexResolver|null */
	private $vatex = null;

	/**
	 * @return EmtvabeVatexResolver
	 */
	public function vatexResolver()
	{
		if ($this->vatex === null) {
			dol_include_once('/emtvabe/class/emtvabevatexsource.class.php');
			$this->vatex = EmtvabeVatexSource::resolver($this->db);
		}
		return $this->vatex;
	}

	/**
	 * Condition on the lines: dated in [from, to], or (when $lateRanges is
	 * given) dated in one of these closed ranges; never a line already kept
	 * in the snapshot of a return.
	 *
	 * @param string                                $alias      Invoice alias
	 * @param string                                $lineAlias  Line alias
	 * @param string                                $source     facture|facture_fourn
	 * @param string                                $from       Y-m-d
	 * @param string                                $to         Y-m-d
	 * @param array<int,array{0:string,1:string}>   $lateRanges Closed ranges whose missing lines are late
	 * @param int[]|null                            $lineIds    Restrict to these lines (ignores dates and snapshots)
	 * @return string
	 */
	private function where($alias, $lineAlias, $source, $from, $to, array $lateRanges, $lineIds)
	{
		if (is_array($lineIds)) {
			return " AND " . $lineAlias . ".rowid IN (" . (empty($lineIds) ? '0' : implode(',', array_map('intval', $lineIds))) . ")";
		}
		$or = array("(" . $alias . ".datef >= '" . $this->db->escape($from) . "' AND " . $alias . ".datef <= '" . $this->db->escape($to) . "')");
		foreach ($lateRanges as $r) {
			$or[] = "(" . $alias . ".datef >= '" . $this->db->escape($r[0]) . "' AND " . $alias . ".datef <= '" . $this->db->escape($r[1]) . "')";
		}
		if (!$this->snapshotFilter) {
			return " AND (" . implode(' OR ', $or) . ")";
		}
		return " AND (" . implode(' OR ', $or) . ")"
			. " AND NOT EXISTS (SELECT 1 FROM " . MAIN_DB_PREFIX . "emtvabe_declaration_line sl INNER JOIN " . MAIN_DB_PREFIX . "emtvabe_declaration sd ON sd.rowid = sl.fk_declaration"
			. " WHERE sd.entity = " . $this->entity . " AND sl.source_type = '" . $source . "' AND sl.fk_source_line = " . $lineAlias . ".rowid)";
	}

	/**
	 * Lines of validated customer invoices.
	 *
	 * @param string                              $from       Y-m-d
	 * @param string                              $to         Y-m-d
	 * @param array<int,array{0:string,1:string}> $lateRanges Closed ranges (late lines)
	 * @param int[]|null                          $lineIds    Only these lines
	 * @param int                                 $docId      Only this invoice (any date, no snapshot filter)
	 * @return EmtvabeLineFact[]
	 */
	public function sales($from, $to, array $lateRanges = array(), $lineIds = null, $docId = 0)
	{
		$types = getDolGlobalString('FACTURE_DEPOSITS_ARE_JUST_PAYMENTS') ? '0,1,2,5' : '0,1,2,3,5';
		$sql = "SELECT f.rowid as docid, f.ref, f.datef, f.type, f.fk_soc, fs.datef as origin_date,"
			. " s.nom as socname, s.tva_intra, c.code as country, te.code as typent,"
			. " d.rowid as lineid, d.product_type, d.tva_tx, d.vat_src_code, d.total_ht, d.total_tva, d.fk_product, p.tva_tx as product_rate,"
			. " rx.rowid as discount_id, fd.type as discount_source_type, fe.emtvabe_operation as doc_op, de.emtvabe_operation as line_op, fse.emtvabe_operation as source_doc_op"
			. " FROM " . MAIN_DB_PREFIX . "facture as f"
			. " INNER JOIN " . MAIN_DB_PREFIX . "facturedet as d ON d.fk_facture = f.rowid"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture as fs ON fs.rowid = f.fk_facture_source"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "societe as s ON s.rowid = f.fk_soc"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "c_country as c ON c.rowid = s.fk_pays"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "c_typent as te ON te.id = s.fk_typent"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON p.rowid = d.fk_product"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "societe_remise_except as rx ON rx.rowid = d.fk_remise_except"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture as fd ON fd.rowid = rx.fk_facture_source"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture_extrafields as fe ON fe.fk_object = f.rowid"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facturedet_extrafields as de ON de.fk_object = d.rowid"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture_extrafields as fse ON fse.fk_object = f.fk_facture_source"
			. " WHERE f.entity = " . $this->entity . " AND f.fk_statut IN (" . ($docId > 0 ? '0,1,2' : '1,2') . ") AND f.type IN (" . $types . ")";
		$sql .= $docId > 0 ? " AND f.rowid = " . (int) $docId : $this->where('f', 'd', 'facture', $from, $to, $lateRanges, $lineIds);
		$sql .= " ORDER BY f.datef, f.rowid, d.rang, d.rowid";
		$out = array();
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('emtvabe: sales ' . $this->db->lasterror(), LOG_ERR);
			return $out;
		}
		while ($o = $this->db->fetch_object($resql)) {
			$f = new EmtvabeLineFact();
			$f->direction = EmtvabeLineFact::SALE;
			$f->sourceType = 'facture';
			$this->fillCommon($f, $o);
			$f->override = (string) $o->line_op;
			// A credit note without its own default takes the one of the invoice it corrects
			$f->docOverride = (string) ($o->doc_op ?: ((int) $o->type === 2 ? $o->source_doc_op : ''));
			$f->docOverrideInherited = (string) $o->doc_op === '' && $f->docOverride !== '';
			$this->fillDiscount($f, $o);
			$out[] = $f;
		}
		$this->db->free($resql);
		return $out;
	}

	/**
	 * Lines of validated supplier invoices, with the purchase profile resolved
	 * (line > product > supplier; empty = default by line type).
	 *
	 * @param string                              $from       Y-m-d
	 * @param string                              $to         Y-m-d
	 * @param array<int,array{0:string,1:string}> $lateRanges Closed ranges (late lines)
	 * @param int[]|null                          $lineIds    Only these lines
	 * @param int                                 $docId      Only this invoice
	 * @return EmtvabeLineFact[]
	 */
	public function purchases($from, $to, array $lateRanges = array(), $lineIds = null, $docId = 0)
	{
		$sql = "SELECT f.rowid as docid, f.ref, f.ref_supplier, f.datef, f.type, f.fk_soc, f.vat_reverse_charge, fs.datef as origin_date,"
			. " s.nom as socname, s.tva_intra, c.code as country, te.code as typent, se.emtvabe_profile as soc_profile, se.emtvabe_supplier_vat,"
			. " d.rowid as lineid, d.product_type, d.tva_tx, d.vat_src_code, d.total_ht, d.tva as total_tva, d.fk_product, p.tva_tx as product_rate,"
			. " pe.emtvabe_profile as product_profile, fe.emtvabe_operation as doc_op, de.emtvabe_operation as line_op,"
			. " de.emtvabe_profile as line_profile, de.emtvabe_rc_rate, rx.rowid as discount_id, fd.type as discount_source_type"
			. " FROM " . MAIN_DB_PREFIX . "facture_fourn as f"
			. " INNER JOIN " . MAIN_DB_PREFIX . "facture_fourn_det as d ON d.fk_facture_fourn = f.rowid"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture_fourn as fs ON fs.rowid = f.fk_facture_source"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "societe as s ON s.rowid = f.fk_soc"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "societe_extrafields as se ON se.fk_object = s.rowid"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "c_country as c ON c.rowid = s.fk_pays"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "c_typent as te ON te.id = s.fk_typent"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "product as p ON p.rowid = d.fk_product"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "product_extrafields as pe ON pe.fk_object = d.fk_product"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "societe_remise_except as rx ON rx.rowid = d.fk_remise_except"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture_fourn as fd ON fd.rowid = rx.fk_invoice_supplier_source"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture_fourn_extrafields as fe ON fe.fk_object = f.rowid"
			. " LEFT JOIN " . MAIN_DB_PREFIX . "facture_fourn_det_extrafields as de ON de.fk_object = d.rowid"
			. " WHERE f.entity = " . $this->entity . " AND f.fk_statut IN (" . ($docId > 0 ? '0,1,2' : '1,2') . ") AND f.type IN (0,1,2,3)";
		$sql .= $docId > 0 ? " AND f.rowid = " . (int) $docId : $this->where('f', 'd', 'facture_fourn', $from, $to, $lateRanges, $lineIds);
		$sql .= " ORDER BY f.datef, f.rowid, d.rang, d.rowid";
		$out = array();
		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('emtvabe: purchases ' . $this->db->lasterror(), LOG_ERR);
			return $out;
		}
		while ($o = $this->db->fetch_object($resql)) {
			$f = new EmtvabeLineFact();
			$f->direction = EmtvabeLineFact::PURCHASE;
			$f->sourceType = 'facture_fourn';
			$this->fillCommon($f, $o);
			if (!empty($o->ref_supplier)) {
				$f->docRef .= ' (' . $o->ref_supplier . ')';
			}
			$f->override = (string) $o->line_op;
			$f->docOverride = (string) $o->doc_op;
			$f->reverseCharge = !empty($o->vat_reverse_charge);
			$f->profileCode = (string) ($o->line_profile ?: ($o->product_profile ?: $o->soc_profile));
			$f->supplierVat = (string) $o->emtvabe_supplier_vat;
			$f->rcRateOverride = ($o->emtvabe_rc_rate === null || $o->emtvabe_rc_rate === '') ? null : (float) $o->emtvabe_rc_rate;
			$this->fillDiscount($f, $o);
			$out[] = $f;
		}
		$this->db->free($resql);
		return $out;
	}

	/**
	 * Negative line made from a discount (llx_societe_remise_except):
	 * - from a deposit invoice: nets the grids of the final invoice;
	 * - from a credit note, or from an excess payment of an invoice: already
	 *   declared with the credit note, or a mere payment: ignored;
	 * - not linked to an invoice (fixed discount of the customer): a price
	 *   reduction, nets the grids.
	 *
	 * @param EmtvabeLineFact $f Fact
	 * @param object          $o Row
	 * @return void
	 */
	private function fillDiscount(EmtvabeLineFact $f, $o)
	{
		if ((float) $o->total_ht >= 0 || empty($o->discount_id) || $o->discount_source_type === null || $o->discount_source_type === '') {
			return;
		}
		if ((string) $o->discount_source_type === '3') {
			$f->depositDeduction = true;
		} else {
			$f->creditNoteDiscount = true;
		}
	}

	/**
	 * @param EmtvabeLineFact $f Fact
	 * @param object          $o Row
	 * @return void
	 */
	private function fillCommon(EmtvabeLineFact $f, $o)
	{
		$f->docId = (int) $o->docid;
		$f->lineId = (int) $o->lineid;
		$f->docRef = (string) $o->ref;
		$f->docDate = substr((string) $o->datef, 0, 10);
		$f->docType = (int) $o->type;
		$f->originDate = $o->origin_date ? substr((string) $o->origin_date, 0, 10) : '';
		$f->socId = (int) $o->fk_soc;
		$f->socName = (string) $o->socname;
		$f->countryCode = (string) $o->country;
		$f->vatNumber = (string) $o->tva_intra;
		$f->isPrivate = ((string) $o->typent === 'TE_PRIVATE');
		$f->productType = (int) $o->product_type;
		$f->rate = (float) $o->tva_tx;
		$f->vatCode = (string) $o->vat_src_code;
		$x = $this->vatexResolver()->resolve($f->rate, $f->vatCode);
		$f->vatex = $x['vatex'];
		$f->vatCategory = $x['category'];
		$f->vatexSource = $x['source'];
		$f->vatIntent = $x['intent'];
		$f->totalHt = (float) $o->total_ht;
		$f->totalVat = (float) $o->total_tva;
		$f->productRate = ($o->fk_product > 0 && $o->product_rate !== null) ? (float) $o->product_rate : null;
	}

	/**
	 * Documents dated in a range that the return leaves out, worth a warning:
	 * drafts and abandoned invoices.
	 *
	 * @param string $from Y-m-d
	 * @param string $to   Y-m-d
	 * @return array<int,array{type:string,id:int,ref:string,status:int}>
	 */
	public function excludedDocuments($from, $to)
	{
		$out = array();
		foreach (array('facture' => 'facture', 'facture_fourn' => 'facture_fourn') as $type => $table) {
			$sql = "SELECT rowid, ref, fk_statut FROM " . MAIN_DB_PREFIX . $table . " WHERE entity = " . $this->entity
				. " AND fk_statut IN (0,3) AND datef >= '" . $this->db->escape($from) . "' AND datef <= '" . $this->db->escape($to) . "'"
				. ($type === 'facture' ? " AND type <> 4 AND (close_code IS NULL OR close_code <> 'replaced')" : "") . " ORDER BY datef, rowid";
			$resql = $this->db->query($sql);
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$out[] = array('type' => $type, 'id' => (int) $o->rowid, 'ref' => (string) $o->ref, 'status' => (int) $o->fk_statut);
			}
		}
		return $out;
	}
}
