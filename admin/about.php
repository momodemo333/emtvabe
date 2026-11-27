<?php
/* Copyright (C) 2026 E-dem SRL <support@e-dem.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    admin/about.php
 * \ingroup emtvabe
 * \brief   About emtvabe: version, licence, sources, disclaimer.
 */

$res = 0;
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
dol_include_once('/emtvabe/lib/emtvabe.lib.php');
dol_include_once('/emtvabe/core/modules/modEmtvabe.class.php');

$langs->loadLangs(array('admin', 'emtvabe@emtvabe'));
if (!$user->admin && !$user->hasRight('emtvabe', 'setup')) {
	accessforbidden();
}
$mod = new modEmtvabe($db);
llxHeader('', $langs->trans('EmtvabeSetup'), '', '', 0, 0, '', '', '', 'mod-emtvabe page-about');
print load_fiche_titre($langs->trans('EmtvabeSetup'), '<a href="' . DOL_URL_ROOT . '/admin/modules.php">' . $langs->trans('BackToModuleList') . '</a>', 'title_setup');
print dol_get_fiche_head(emtvabe_admin_prepare_head(), 'about', '', -1, 'fa-landmark');
print '<h3>emtvabe ' . dol_escape_htmltag($mod->version) . '</h3>';
print '<p>' . $langs->trans('EmtvabeAboutText') . '</p>';
print '<p>' . $langs->trans('EmtvabeAboutSources') . '</p>';
print '<p><a href="https://github.com/momodemo333/emtvabe" target="_blank" rel="noopener">github.com/momodemo333/emtvabe</a> — GPL v3 — <a href="https://www.e-dem.com" target="_blank" rel="noopener">E-dem</a></p>';
print info_admin($langs->trans('EmtvabeDisclaimer'), 0, 0, 'warning');
print dol_get_fiche_end();
llxFooter();
$db->close();
