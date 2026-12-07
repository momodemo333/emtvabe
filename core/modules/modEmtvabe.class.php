<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */

// Not a page: nothing to run when the file is requested directly.
if (!defined('DOL_VERSION') && PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit;
}

/**
 * \defgroup emtvabe Module emtvabe
 * \brief    Belgian VAT: periodic return (Intervat XML), intra-community
 *           listing, annual client listing, VAT mentions on invoices.
 *
 * \file     core/modules/modEmtvabe.class.php
 * \ingroup  emtvabe
 * \brief    Descriptor of module emtvabe.
 */

include_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';

class modEmtvabe extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;

		$this->numero = 491417;
		$this->rights_class = 'emtvabe';
		$this->family = 'financial';
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'Belgian VAT: periodic return with Intervat XML, intra-community listing, annual client listing, VAT mentions on invoices';
		$this->descriptionlong = 'Prepares the Belgian periodic VAT return (form 625 grids) from validated customer and supplier invoices, with drill-down to the invoices, alerts, traced adjustments, carry-over, frozen periods and an Intervat XML file validated against the official XSD. Also produces the intra-community listing and the annual client listing, and prints the Belgian VAT mentions on invoices. Not affiliated with the FPS Finance: you and your accountant remain responsible for your returns.';
		$this->editor_name = 'E-dem SRL';
		$this->editor_url = 'https://www.e-dem.com';

		$this->version = '1.2.0';
		$this->const_name = 'MAIN_MODULE_' . strtoupper($this->name);
		$this->picto = 'fa-landmark';
		$this->url_last_version = $this->edemVersionCheckUrl('https://www.e-dem.com/dolibarr/emtvabe/last_version.php');

		$this->module_parts = array(
			'triggers' => 0,
			'hooks' => array(
				'main',
				'pdfgeneration',
			),
			'models' => 0,
			'css' => array('/emtvabe/css/emtvabe.css'),
			'js' => array(),
			'menus' => 0,
			'tpl' => 0,
			'moduleforexternal' => 0,
		);

		$this->dirs = array('/emtvabe/temp');
		$this->config_page_url = array('setup.php@emtvabe');

		$this->hidden = false;
		$this->depends = array('modFacture', 'modSociete');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('emtvabe@emtvabe');

		$this->phpmin = array(8, 1);
		$this->need_dolibarr_version = array(18, 0);

		$this->const = array(
			array('EMTVABE_REGIME', 'chaine', 'normal', 'VAT regime of the company: normal or franchise', 0, 'current', 0),
			array('EMTVABE_MENTIONS_ON_PDF', 'chaine', '1', 'Print the Belgian VAT mentions on invoices', 0, 'current', 0),
			array('EMTVABE_ET14000', 'chaine', '0', 'Authorisation ET 14000: import VAT deferred to the return', 0, 'current', 0),
			array('EMTVABE_REGULARIZE_RC', 'chaine', '0', 'Regularise VAT of credit notes received on reverse-charged purchases in grids 61 / 62', 0, 'current', 0),
		);

		if (!isset($conf->emtvabe) || !isset($conf->emtvabe->enabled)) {
			$conf->emtvabe = new stdClass();
			$conf->emtvabe->enabled = 0;
		}

		$this->tabs = array(
			'invoice:+emtvabe:EmtvabeTab:emtvabe@emtvabe:$user->hasRight("emtvabe", "read"):/emtvabe/card.php?element=facture&id=__ID__',
			'supplier_invoice:+emtvabe:EmtvabeTab:emtvabe@emtvabe:$user->hasRight("emtvabe", "read"):/emtvabe/card.php?element=facture_fourn&id=__ID__',
		);

		$this->dictionaries = array();
		$this->boxes = array();
		$this->cronjobs = array();

		$this->rights = array();
		$r = 0;
		$this->rights[$r] = array((int) ($this->numero . '01'), 'Read Belgian VAT returns and listings', 'r', 0, 'read', '');
		$r++;
		$this->rights[$r] = array((int) ($this->numero . '02'), 'Prepare returns: overrides, adjustments, files', 'w', 0, 'prepare', '');
		$r++;
		$this->rights[$r] = array((int) ($this->numero . '03'), 'Close and reopen periods', 'w', 0, 'close', '');
		$r++;
		$this->rights[$r] = array((int) ($this->numero . '04'), 'Set up the Belgian VAT module', 'w', 0, 'setup', '');

		$this->menu = array();
		$r = 0;
		$common = array('mainmenu' => 'billing', 'langs' => 'emtvabe@emtvabe', 'enabled' => 'isModEnabled("emtvabe")', 'target' => '', 'user' => 0);
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing',
			'type' => 'left',
			'titre' => 'EmtvabeMenu',
			'prefix' => img_picto('', 'fa-landmark', 'class="pictofixedwidth"'),
			'leftmenu' => 'emtvabe',
			'url' => '/emtvabe/index.php',
			'position' => 1100 + $r,
			'perms' => '$user->hasRight("emtvabe", "read")',
		) + $common;
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=emtvabe',
			'type' => 'left',
			'titre' => 'EmtvabeMenuReturns',
			'leftmenu' => 'emtvabe_returns',
			'url' => '/emtvabe/index.php',
			'position' => 1100 + $r,
			'perms' => '$user->hasRight("emtvabe", "read")',
		) + $common;
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=emtvabe',
			'type' => 'left',
			'titre' => 'EmtvabeMenuIntra',
			'leftmenu' => 'emtvabe_intra',
			'url' => '/emtvabe/intracom.php',
			'position' => 1100 + $r,
			'perms' => '$user->hasRight("emtvabe", "read")',
		) + $common;
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=emtvabe',
			'type' => 'left',
			'titre' => 'EmtvabeMenuClientListing',
			'leftmenu' => 'emtvabe_lk',
			'url' => '/emtvabe/clientlisting.php',
			'position' => 1100 + $r,
			'perms' => '$user->hasRight("emtvabe", "read")',
		) + $common;
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=emtvabe',
			'type' => 'left',
			'titre' => 'EmtvabeMenuSuppliers',
			'leftmenu' => 'emtvabe_suppliers',
			'url' => '/emtvabe/suppliers.php',
			'position' => 1100 + $r,
			'perms' => '$user->hasRight("emtvabe", "prepare")',
		) + $common;
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=emtvabe',
			'type' => 'left',
			'titre' => 'Setup',
			'leftmenu' => 'emtvabe_setup',
			'url' => '/emtvabe/admin/setup.php',
			'position' => 1100 + $r,
			'perms' => '$user->hasRight("emtvabe", "setup")',
			'langs' => 'admin',
		) + $common;
	}

	/**
	 * Called when the module is enabled: tables, constants, rights, menus, then
	 * every migration (idempotent).
	 *
	 * @param string $options Options when enabling module ('', 'noboxes')
	 * @return int 1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/emtvabe/sql/');
		if ($result < 0) {
			return -1;
		}

		dol_include_once('/emtvabe/class/emtvabemigrations.class.php');
		$res = EmtvabeMigrations::createHelper($this->db)->forceRunAll();
		if (!empty($res['errors'])) {
			dol_syslog('emtvabe: init migrations: ' . implode(' | ', $res['errors']), LOG_ERR);
		}

		return $this->_init(array(), $options);
	}

	/**
	 * Called when the module is disabled. Data, tables and settings are kept.
	 *
	 * @param string $options Options
	 * @return int 1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}

	/**
	 * Build the version-check URL called by Dolibarr (Setup > Modules > "Check for updates").
	 * Adds anonymous usage statistics (E-dem telemetry protocol v1): module, Dolibarr and PHP versions,
	 * plus one-way hashes identifying the installation. No personal data, no network call, no SQL.
	 *
	 * @param string $baseUrl Version file URL
	 * @return string
	 */
	private function edemVersionCheckUrl($baseUrl)
	{
		try {
			global $conf, $dolibarr_main_prod;
			$secret = '';
			$src = 'u';
			if (is_object($conf) && isset($conf->file) && !empty($conf->file->instance_unique_id)) {
				$secret = (string) $conf->file->instance_unique_id;
			}
			if ($secret === '') {
				// Old installation without instance_unique_id: fall back on its paths
				$secret = (defined('DOL_DOCUMENT_ROOT') ? DOL_DOCUMENT_ROOT : '').'|'.(defined('DOL_DATA_ROOT') ? DOL_DATA_ROOT : '');
				$src = 'p';
			}
			$host = defined('DOL_MAIN_URL_ROOT') ? strtolower((string) parse_url(DOL_MAIN_URL_ROOT, PHP_URL_HOST)) : '';
			$params = array(
				't' => 1,
				'v' => (string) $this->version,
				'dv' => defined('DOL_VERSION') ? DOL_VERSION : '',
				'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
				'iid' => substr(hash('sha256', 'edem-telemetry-v1|'.$secret), 0, 32),
				'hid' => substr(hash('sha256', 'edem-telemetry-v1|'.$secret.'|'.$host), 0, 32),
				'src' => $src,
				'env' => empty($dolibarr_main_prod) ? 'dev' : 'prod',
			);
			return $baseUrl.'?'.http_build_query($params, '', '&');
		} catch (\Throwable $e) {
			return $baseUrl;
		}
	}
}
