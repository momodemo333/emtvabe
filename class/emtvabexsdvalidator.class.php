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
 * \file    class/emtvabexsdvalidator.class.php
 * \ingroup emtvabe
 * \brief   Validation of the produced XML against the official Intervat XSD
 *          shipped in xsd/ (unchanged copies, see xsd/README.md).
 */

class EmtvabeXsdValidator
{
	const SCHEMAS = array(
		'TVA' => 'NewTVA-in_v0_9.xsd',
		'ICO' => 'NewICO-in_v0_9.xsd',
		'LK' => 'NewLK-in_v0_9.xsd',
	);

	/**
	 * @param string $kind TVA, ICO or LK
	 * @return string Path of the schema
	 */
	public static function schemaPath($kind)
	{
		return dirname(__DIR__) . '/xsd/' . self::SCHEMAS[$kind];
	}

	/**
	 * Validate an XML string.
	 *
	 * @param string $xml  XML
	 * @param string $kind TVA, ICO or LK
	 * @return string[] Errors (empty = valid)
	 */
	public static function validate($xml, $kind)
	{
		if (!isset(self::SCHEMAS[$kind])) {
			return array('Unknown schema ' . $kind);
		}
		if (!class_exists('DOMDocument')) {
			return array('PHP extension dom is missing');
		}
		$prev = libxml_use_internal_errors(true);
		libxml_clear_errors();
		$doc = new DOMDocument();
		$errors = array();
		if (!$doc->loadXML($xml, LIBXML_NONET)) {
			$errors[] = 'XML not well formed';
		} elseif (!$doc->schemaValidate(self::schemaPath($kind))) {
			$errors[] = 'XSD';
		}
		foreach (libxml_get_errors() as $e) {
			$errors[] = trim($e->message) . ' (line ' . $e->line . ')';
		}
		libxml_clear_errors();
		libxml_use_internal_errors($prev);
		if (count($errors) > 1 && $errors[0] === 'XSD') {
			array_shift($errors);
		}
		return $errors;
	}
}
