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
 * \file    class/emtvabereturnbuilder.class.php
 * \ingroup emtvabe
 * \brief   Whole periodic return from a list of lines: classification,
 *          postings, totals, alerts and checks. Pure class (the unit tests run
 *          the official examples through it).
 */

require_once __DIR__ . '/emtvabeclassifier.class.php';
require_once __DIR__ . '/emtvabegridmapper.class.php';
require_once __DIR__ . '/emtvabecalculator.class.php';

class EmtvabeReturnBuilder
{
	/** @var EmtvabeClassifier */
	private $classifier;

	/** @var EmtvabeGridMapper */
	private $mapper;

	/** @var array<string,array<string,mixed>> */
	private $profiles;

	/**
	 * @param array<string,array<string,mixed>> $profiles Purchase profiles by code (grid, pct, rc_rate)
	 * @param array<string,mixed>               $options  et14000, regularize_rc
	 */
	public function __construct(array $profiles = array(), array $options = array())
	{
		$this->classifier = new EmtvabeClassifier($options);
		$this->mapper = new EmtvabeGridMapper($options);
		$this->profiles = $profiles + EmtvabeGridMapper::defaultProfiles();
	}

	/**
	 * Profile of a purchase line: resolved code, else default by line type.
	 *
	 * @param EmtvabeLineFact $f Line
	 * @return array{code:string,grid:string,pct:float,rc_rate:float|null}
	 */
	public function profileOf(EmtvabeLineFact $f)
	{
		$code = $f->profileCode;
		if ($code === '' || !isset($this->profiles[$code])) {
			$code = (int) $f->productType === 0 ? 'GOODS' : 'SERVICES';
		}
		return array('code' => $code) + $this->profiles[$code];
	}

	/**
	 * Classify and post one line.
	 *
	 * @param EmtvabeLineFact $f Line
	 * @return array<string,mixed> fact, code, trace, alerts, postings, profile
	 */
	public function item(EmtvabeLineFact $f)
	{
		if ($f->direction === EmtvabeLineFact::PURCHASE) {
			$profile = $this->profileOf($f);
			if ($f->profileCode === '' || !isset($this->profiles[$f->profileCode])) {
				$f->profileCode = $profile['code'];
			}
		} else {
			$profile = null;
		}
		$c = $this->classifier->classify($f);
		$postings = $c['code'] !== '' ? $this->mapper->postings($c['code'], $f, $profile) : array();
		$tax = array('category' => '', 'vatex' => '', 'conflict' => false);
		if ($f->direction !== EmtvabeLineFact::PURCHASE && $c['code'] !== '') {
			$tax = EmtvabeVatexResolver::forOperation($c['code'], $f->vatex);
			// Only a classification chosen by the user can contradict the VAT
			// code of the line; the automatic rules already warn on their own.
			if ($tax['conflict'] && in_array($c['trace'], array('EmtvabeRuleOverrideLine', 'EmtvabeRuleOverrideDoc'), true)) {
				$c['alerts'][] = array('level' => EmtvabeClassifier::WARN, 'key' => 'EmtvabeAlertVatexOverridden');
			}
		}
		return array('fact' => $f, 'code' => $c['code'], 'trace' => $c['trace'], 'alerts' => $c['alerts'], 'postings' => $postings, 'profile' => $profile,
			'category' => $tax['category'], 'vatex' => $tax['vatex']);
	}

	/**
	 * Build the return.
	 *
	 * @param EmtvabeLineFact[]   $facts       Lines (period + late lines)
	 * @param array<string,float> $adjustments Manual adjustments per grid
	 * @param array<string,float> $carryIn     Carry-over per grid
	 * @return array<string,mixed> items, result (see EmtvabeCalculator::compute), blocking, warnings, checks
	 */
	public function build(array $facts, array $adjustments = array(), array $carryIn = array())
	{
		$items = array();
		$all = array();
		$blocking = array();
		$warnings = array();
		foreach ($facts as $f) {
			$it = $this->item($f);
			$items[] = $it;
			foreach ($it['postings'] as $p) {
				$all[] = $p;
			}
			foreach ($it['alerts'] as $a) {
				$entry = array('key' => $a['key'], 'fact' => $f);
				if ($a['level'] === EmtvabeClassifier::BLOCK) {
					$blocking[] = $entry;
				} else {
					$warnings[] = $entry;
				}
			}
		}
		$result = EmtvabeCalculator::compute($all, $adjustments, $carryIn);
		foreach ($result['errors'] as $e) {
			$blocking[] = array('key' => $e['key'], 'grid' => $e['grid'], 'amount' => $e['amount']);
		}
		return array(
			'items' => $items,
			'result' => $result,
			'blocking' => $blocking,
			'warnings' => $warnings,
			'checks' => EmtvabeCalculator::checks($result['grids']),
		);
	}
}
