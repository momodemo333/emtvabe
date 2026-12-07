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
 * \file    class/emtvabeperiod.class.php
 * \ingroup emtvabe
 * \brief   A VAT return period (month or calendar quarter): bounds, key,
 *          legal due date. Pure class (no Dolibarr dependency).
 */

class EmtvabePeriod
{
	const MONTH = 'M';
	const QUARTER = 'Q';

	/**
	 * Due dates published in the official VAT calendar of the SPF Finances
	 * (finances.belgium.be/fr/entreprises/tva/calendrier-tva, read 27/11/2026).
	 * They win over the computed rule. Key: YYYY-Mnn / YYYY-Qn.
	 */
	const OFFICIAL_DUE_DATES = array(
		'2025-Q4' => '2026-01-26',
		'2026-Q1' => '2026-04-27',
		'2026-Q2' => '2026-07-25',
		'2026-Q3' => '2026-10-25',
		'2026-Q4' => '2027-01-25',
		'2026-M11' => '2026-12-21',
		'2026-M12' => '2027-01-20',
	);

	/** @var string M or Q */
	public $type;

	/** @var int */
	public $year;

	/** @var int Month 1-12 or quarter 1-4 */
	public $num;

	/**
	 * @param string $type M or Q
	 * @param int    $year Year
	 * @param int    $num  Month or quarter
	 * @throws InvalidArgumentException
	 */
	public function __construct($type, $year, $num)
	{
		$type = strtoupper((string) $type);
		$year = (int) $year;
		$num = (int) $num;
		if (!in_array($type, array(self::MONTH, self::QUARTER), true) || $year < 2000 || $year > 2999
			|| $num < 1 || $num > ($type === self::MONTH ? 12 : 4)) {
			throw new InvalidArgumentException('Invalid VAT period ' . $type . ' ' . $year . ' ' . $num);
		}
		$this->type = $type;
		$this->year = $year;
		$this->num = $num;
	}

	/**
	 * Period of the given type that contains a date.
	 *
	 * @param string $type M or Q
	 * @param string $date Y-m-d
	 * @return EmtvabePeriod
	 */
	public static function containing($type, $date)
	{
		$y = (int) substr($date, 0, 4);
		$m = (int) substr($date, 5, 2);
		return new self($type, $y, strtoupper($type) === self::MONTH ? $m : (int) ceil($m / 3));
	}

	/**
	 * Parse a key YYYY-Mnn / YYYY-Qn.
	 *
	 * @param string $key Key
	 * @return EmtvabePeriod|null
	 */
	public static function fromKey($key)
	{
		if (!preg_match('/^(\d{4})-(M|Q)(\d{1,2})$/', (string) $key, $m)) {
			return null;
		}
		try {
			return new self($m[2], (int) $m[1], (int) $m[3]);
		} catch (InvalidArgumentException $e) {
			return null;
		}
	}

	/**
	 * @return string YYYY-Mnn or YYYY-Qn
	 */
	public function key()
	{
		return $this->year . '-' . $this->type . ($this->type === self::MONTH ? sprintf('%02d', $this->num) : $this->num);
	}

	/**
	 * @return string First day, Y-m-d
	 */
	public function start()
	{
		$m = $this->type === self::MONTH ? $this->num : ($this->num - 1) * 3 + 1;
		return sprintf('%04d-%02d-01', $this->year, $m);
	}

	/**
	 * @return string Last day, Y-m-d
	 */
	public function end()
	{
		$m = $this->type === self::MONTH ? $this->num : $this->num * 3;
		$days = (int) date('t', mktime(12, 0, 0, $m, 1, $this->year));
		return sprintf('%04d-%02d-%02d', $this->year, $m, $days);
	}

	/**
	 * @return EmtvabePeriod
	 */
	public function next()
	{
		$max = $this->type === self::MONTH ? 12 : 4;
		return $this->num < $max ? new self($this->type, $this->year, $this->num + 1) : new self($this->type, $this->year + 1, 1);
	}

	/**
	 * @return EmtvabePeriod
	 */
	public function previous()
	{
		$max = $this->type === self::MONTH ? 12 : 4;
		return $this->num > 1 ? new self($this->type, $this->year, $this->num - 1) : new self($this->type, $this->year - 1, $max);
	}

	/**
	 * Is a date (Y-m-d) inside the period?
	 *
	 * @param string $date Date
	 * @return bool
	 */
	public function contains($date)
	{
		$d = substr((string) $date, 0, 10);
		return $d >= $this->start() && $d <= $this->end();
	}

	/**
	 * Is the period over (its last day is before the reference date)?
	 *
	 * @param string $today Y-m-d
	 * @return bool
	 */
	public function isOver($today)
	{
		return $this->end() < substr((string) $today, 0, 10);
	}

	/**
	 * Legal due date for filing and payment.
	 * Rule since 01/01/2025: monthly returns on the 20th of the next month
	 * (moved to the next working day when it is a Saturday or Sunday), quarterly
	 * returns on the 25th of the month after the quarter. Dates of the official
	 * calendar win. Public holidays are not computed: the screen says to check
	 * the official calendar.
	 *
	 * @return array{date:string,official:bool}
	 */
	public function dueDate()
	{
		$k = $this->key();
		if (isset(self::OFFICIAL_DUE_DATES[$k])) {
			return array('date' => self::OFFICIAL_DUE_DATES[$k], 'official' => true);
		}
		$ts = strtotime($this->end() . ' 12:00:00') + 86400;
		$y = (int) date('Y', $ts);
		$m = (int) date('n', $ts);
		if ($this->type === self::MONTH) {
			$due = mktime(12, 0, 0, $m, 20, $y);
			while ((int) date('N', $due) >= 6) {
				$due += 86400;
			}
		} else {
			$due = mktime(12, 0, 0, $m, 25, $y);
		}
		return array('date' => date('Y-m-d', $due), 'official' => false);
	}

	/**
	 * All periods of a year.
	 *
	 * @param string $type M or Q
	 * @param int    $year Year
	 * @return EmtvabePeriod[]
	 */
	public static function ofYear($type, $year)
	{
		$out = array();
		$max = strtoupper($type) === self::MONTH ? 12 : 4;
		for ($i = 1; $i <= $max; $i++) {
			$out[] = new self($type, $year, $i);
		}
		return $out;
	}
}
