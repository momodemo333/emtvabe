<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 * GPL v3 or later.
 *
 * Unit tests run on the pure classes only: no Dolibarr needed.
 */

define('EMTVABE_MODULE_DIR', dirname(__DIR__));

foreach (array('emtvabevatnumber', 'emtvabeperiod', 'emtvabelinefact', 'emtvabeclassifier', 'emtvabegridmapper',
	'emtvabecalculator', 'emtvabereturnbuilder', 'emtvabeintervatxml', 'emtvabexsdvalidator', 'emtvabelistingbuilder',
	'emtvabementionresolver', 'emtvabevatexresolver') as $c) {
	require_once EMTVABE_MODULE_DIR . '/class/' . $c . '.class.php';
}
require_once __DIR__ . '/Fixtures/DatasetA.php';
