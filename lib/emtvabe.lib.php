<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    lib/emtvabe.lib.php
 * \ingroup emtvabe
 * \brief   Shared helpers of the pages.
 */

dol_include_once('/emtvabe/class/emtvabedeclarationservice.class.php');

/**
 * @return array<int,array<int,string>> Tabs of the setup
 */
function emtvabe_admin_prepare_head()
{
	global $langs;
	$langs->load('emtvabe@emtvabe');
	$h = 0;
	$head = array();
	$head[$h++] = array(dol_buildpath('/emtvabe/admin/setup.php', 1), $langs->trans('Settings'), 'settings');
	$head[$h++] = array(dol_buildpath('/emtvabe/admin/setup.php', 1) . '?tab=profiles', $langs->trans('EmtvabeProfiles'), 'profiles');
	$head[$h++] = array(dol_buildpath('/emtvabe/admin/setup.php', 1) . '?tab=mentions', $langs->trans('EmtvabeMentions'), 'mentions');
	$head[$h++] = array(dol_buildpath('/emtvabe/admin/setup.php', 1) . '?tab=vatex', $langs->trans('EmtvabeVatexTab'), 'vatex');
	$head[$h++] = array(dol_buildpath('/emtvabe/admin/about.php', 1), $langs->trans('About'), 'about');
	return $head;
}

/**
 * @param EmtvabePeriod $p   Period
 * @param string        $tab Active tab
 * @return array<int,array<int,string>> Tabs of a return
 */
function emtvabe_declaration_head(EmtvabePeriod $p, $tab = '')
{
	global $langs;
	$url = dol_buildpath('/emtvabe/declaration.php', 1) . '?period=' . urlencode($p->key());
	$head = array();
	foreach (array('grids' => 'EmtvabeTabGrids', 'detail' => 'EmtvabeTabDetail', 'alerts' => 'EmtvabeTabAlerts', 'adjust' => 'EmtvabeTabAdjustments', 'files' => 'EmtvabeTabFiles', 'journal' => 'EmtvabeTabJournal') as $k => $label) {
		$head[] = array($url . '&tab=' . $k, $langs->trans($label), $k);
	}
	return $head;
}

/**
 * Human label of a period ("4e trimestre 2026", "Décembre 2026").
 *
 * @param EmtvabePeriod $p Period
 * @return string
 */
function emtvabe_period_label(EmtvabePeriod $p)
{
	global $langs;
	if ($p->type === EmtvabePeriod::QUARTER) {
		return $langs->trans('EmtvabeQuarterLabel', $p->num, $p->year);
	}
	return ucfirst($langs->trans('Month' . sprintf('%02d', $p->num))) . ' ' . $p->year;
}

/**
 * Label of a grid.
 *
 * @param string $g Grid
 * @return string
 */
function emtvabe_grid_label($g)
{
	global $langs;
	$g = str_pad((string) $g, 2, '0', STR_PAD_LEFT);
	return $langs->trans('EmtvabeGrid' . $g);
}

/**
 * Link to the invoice of a line.
 *
 * @param string $sourceType facture|facture_fourn
 * @param int    $id         Document id
 * @param string $ref        Reference
 * @return string HTML
 */
function emtvabe_doc_link($sourceType, $id, $ref)
{
	$url = $sourceType === 'facture_fourn' ? DOL_URL_ROOT . '/fourn/facture/card.php?facid=' . (int) $id : DOL_URL_ROOT . '/compta/facture/card.php?facid=' . (int) $id;
	$picto = $sourceType === 'facture_fourn' ? 'supplier_invoice' : 'bill';
	return '<a href="' . $url . '">' . img_picto('', $picto, 'class="pictofixedwidth"') . dol_escape_htmltag($ref) . '</a>';
}

/**
 * Amount with two decimals, no currency.
 *
 * @param float $v Amount
 * @return string
 */
function emtvabe_amount($v)
{
	return price((float) $v, 0, '', 1, -1, 2);
}

/**
 * Responsibility disclaimer shown on every screen.
 *
 * @return string HTML
 */
function emtvabe_disclaimer()
{
	global $langs;
	return '<div class="opacitymedium small emtvabe-disclaimer">' . img_picto('', 'info', 'class="pictofixedwidth"') . $langs->trans('EmtvabeDisclaimer') . '</div>';
}

/**
 * Selector of operation code.
 *
 * @param string $name      Field name
 * @param string $direction sale|purchase
 * @param string $selected  Value
 * @return string HTML
 */
function emtvabe_select_operation($name, $direction, $selected)
{
	global $langs;
	$codes = $direction === 'purchase' ? EmtvabeClassifier::purchaseCodes() : EmtvabeClassifier::saleCodes();
	$out = '<select class="flat minwidth200" name="' . dol_escape_htmltag($name) . '"><option value="">' . dol_escape_htmltag($langs->trans('EmtvabeAutomatic')) . '</option>';
	foreach ($codes as $c) {
		$out .= '<option value="' . $c . '"' . ($c === $selected ? ' selected' : '') . '>' . dol_escape_htmltag($langs->trans('EmtvabeOp_' . $c)) . '</option>';
	}
	return $out . '</select>';
}

/**
 * Selector of purchase profile.
 *
 * @param string                           $name     Field name
 * @param array<string,array<string,mixed>> $profiles Profiles
 * @param string                           $selected Value
 * @param string                           $emptyLabel Label of the empty choice
 * @return string HTML
 */
function emtvabe_select_profile($name, array $profiles, $selected, $emptyLabel = '')
{
	global $langs;
	$out = '<select class="flat minwidth200" name="' . dol_escape_htmltag($name) . '"><option value="">' . dol_escape_htmltag($emptyLabel !== '' ? $emptyLabel : $langs->trans('EmtvabeAutomatic')) . '</option>';
	foreach ($profiles as $code => $p) {
		$out .= '<option value="' . dol_escape_htmltag($code) . '"' . ((string) $code === $selected ? ' selected' : '') . '>' . dol_escape_htmltag(emtvabe_profile_label($code, $p)) . '</option>';
	}
	return $out . '</select>';
}

/**
 * @param string              $code Profile code
 * @param array<string,mixed> $p    Profile
 * @return string
 */
function emtvabe_profile_label($code, array $p)
{
	global $langs;
	$label = $langs->trans('EmtvabeProfile_' . $code);
	if ($label === 'EmtvabeProfile_' . $code) {
		$label = $code;
	}
	if (empty($p['grid'])) {
		return $label;
	}
	return $label . ' (' . $p['grid'] . ', ' . price2num($p['pct'], 2) . ' %)';
}

/**
 * Write an extrafield value of an object (insert or update the row).
 *
 * @param DoliDB      $db      Database handler
 * @param string      $table   Extrafields table without prefix (e.g. facturedet_extrafields)
 * @param int         $id      Object id
 * @param string      $field   Column
 * @param string|null $value   Value (null or '' = empty)
 * @return bool
 */
function emtvabe_set_extrafield($db, $table, $id, $field, $value)
{
	$val = ($value === null || $value === '') ? 'NULL' : "'" . $db->escape((string) $value) . "'";
	$resql = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . $table . " WHERE fk_object = " . (int) $id);
	if ($resql && $db->num_rows($resql) > 0) {
		return (bool) $db->query("UPDATE " . MAIN_DB_PREFIX . $table . " SET " . $field . " = " . $val . " WHERE fk_object = " . (int) $id);
	}
	if ($val === 'NULL') {
		return true;
	}
	return (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . $table . " (fk_object, " . $field . ") VALUES (" . (int) $id . ", " . $val . ")");
}
