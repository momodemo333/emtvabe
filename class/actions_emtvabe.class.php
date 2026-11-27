<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    class/actions_emtvabe.class.php
 * \ingroup emtvabe
 * \brief   Hooks: automatic database migrations, Belgian VAT mentions on the
 *          PDF of customer invoices (any PDF model, no model of our own).
 *
 * The mentions are added in memory to the free text of invoices
 * (INVOICE_FREE_TEXT) before the PDF is built and removed right after,
 * nothing is written to the database. Removal takes out exactly the text we
 * added (instead of restoring a saved value), so that another module doing
 * the same on the same constant (emRecupel) never sees its text leak.
 */

class ActionsEmtvabe
{
	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var string[] */
	public $errors = array();

	/** @var array<string,mixed> */
	public $results = array();

	/** @var string */
	public $resprints = '';

	/** @var array<int,string> Text added per document (spl_object_id) */
	private static $added = array();

	/** @var string Last text added to a PDF (read by the integration tests) */
	public static $lastAdded = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Run pending database migrations after a file-only upgrade.
	 *
	 * @param array<string,mixed> $parameters  Parameters
	 * @param object|null         $object      Object
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function printCommonFooter($parameters, &$object, &$action, $hookmanager)
	{
		if (isModEnabled('emtvabe') && getDolGlobalString('EMTVABE_DB_VERSION') !== '1.0.0') {
			dol_include_once('/emtvabe/class/emtvabemigrations.class.php');
			if (class_exists('EmtvabeMigrations')) {
				EmtvabeMigrations::runIfNeeded($this->db);
			}
		}
		return 0;
	}

	/**
	 * Text of a mention in the language of the document: setup override
	 * (EMTVABE_MENTION_<KEY>_<fr|nl|en>) or language file.
	 *
	 * @param string    $key         Mention key
	 * @param Translate $outputlangs Language of the document
	 * @return string
	 */
	public static function mentionText($key, $outputlangs)
	{
		$lang = strtolower(substr((string) $outputlangs->defaultlang, 0, 2));
		$custom = getDolGlobalString('EMTVABE_MENTION_' . $key . '_' . strtoupper($lang));
		if ($custom !== '') {
			return $custom;
		}
		return $outputlangs->transnoentities('EmtvabeMention_' . $key);
	}

	/**
	 * Mentions of a customer invoice.
	 *
	 * @param DoliDB    $db          Database handler
	 * @param int       $invoiceId   Invoice id
	 * @param Translate $outputlangs Language
	 * @return array{keys:string[],texts:string[],warnings:string[],codes:array<int,string>}
	 */
	public static function mentionsOf($db, $invoiceId, $outputlangs)
	{
		global $conf;
		dol_include_once('/emtvabe/class/emtvabedeclarationservice.class.php');
		dol_include_once('/emtvabe/class/emtvabementionresolver.class.php');
		$svc = new EmtvabeDeclarationService($db, $conf->entity);
		$b = $svc->builder();
		$codes = array();
		foreach ($svc->repo->sales('', '', array(), null, (int) $invoiceId) as $f) {
			$codes[$f->lineId] = $b->item($f)['code'];
		}
		$choice = '';
		$resql = $db->query("SELECT emtvabe_mention FROM " . MAIN_DB_PREFIX . "facture_extrafields WHERE fk_object = " . (int) $invoiceId);
		if ($resql && ($o = $db->fetch_object($resql))) {
			$choice = (string) $o->emtvabe_mention;
		}
		$r = EmtvabeMentionResolver::resolve(array_values($codes), EmtvabeDeclarationService::settings()['regime'], $choice);
		$texts = array();
		foreach ($r['keys'] as $k) {
			$texts[] = self::mentionText($k, $outputlangs);
		}
		return array('keys' => $r['keys'], 'texts' => $texts, 'warnings' => $r['warnings'], 'codes' => $codes);
	}

	/**
	 * Add the mentions to the free text of the invoice, in memory.
	 *
	 * @param array<string,mixed> $parameters  Hook parameters (object, outputlangs)
	 * @param CommonObject        $object      Document
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function beforePDFCreation($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $mysoc;
		if (!isModEnabled('emtvabe') || !getDolGlobalInt('EMTVABE_MENTIONS_ON_PDF', 1) || !is_object($object) || empty($object->id) || !empty($object->specimen)) {
			return 0;
		}
		if (($object->element ?? '') !== 'facture' || ($mysoc->country_code ?? '') !== 'BE') {
			return 0;
		}
		try {
			$outputlangs = (isset($parameters['outputlangs']) && is_object($parameters['outputlangs'])) ? $parameters['outputlangs'] : $GLOBALS['langs'];
			$outputlangs->loadLangs(array('emtvabe@emtvabe'));
			$m = self::mentionsOf($this->db, (int) $object->id, $outputlangs);
			if (empty($m['texts'])) {
				return 0;
			}
			$text = implode("\n", $m['texts']);
			$current = getDolGlobalString('INVOICE_FREE_TEXT');
			$conf->global->INVOICE_FREE_TEXT = $text . ($current !== '' ? "\n" . $current : '');
			self::$added[spl_object_id($object)] = $text;
			self::$lastAdded = $text;
		} catch (\Throwable $e) {
			dol_syslog('emtvabe: beforePDFCreation ' . $e->getMessage(), LOG_ERR);
		}
		return 0;
	}

	/**
	 * Remove exactly the text added for this document.
	 *
	 * @param array<string,mixed> $parameters  Hook parameters (object = document)
	 * @param object              $object      PDF model
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function afterPDFCreation($parameters, &$object, &$action, $hookmanager)
	{
		global $conf;
		$doc = isset($parameters['object']) && is_object($parameters['object']) ? $parameters['object'] : null;
		if ($doc === null) {
			return 0;
		}
		$k = spl_object_id($doc);
		if (!isset(self::$added[$k])) {
			return 0;
		}
		$text = self::$added[$k];
		unset(self::$added[$k]);
		$conf->global->INVOICE_FREE_TEXT = self::removeText((string) ($conf->global->INVOICE_FREE_TEXT ?? ''), $text);
		if ($conf->global->INVOICE_FREE_TEXT === '') {
			unset($conf->global->INVOICE_FREE_TEXT);
		}
		return 0;
	}

	/**
	 * Remove once a text we prepended (with its line break) from a free text.
	 *
	 * @param string $current Free text now
	 * @param string $text    Text added
	 * @return string
	 */
	public static function removeText($current, $text)
	{
		foreach (array($text . "\n", "\n" . $text, $text) as $needle) {
			$pos = strpos($current, $needle);
			if ($pos !== false) {
				return substr($current, 0, $pos) . substr($current, $pos + strlen($needle));
			}
		}
		return $current;
	}
}
