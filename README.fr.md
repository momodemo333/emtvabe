# emtvabe — TVA belge pour Dolibarr

[![Licence : GPL v3](https://img.shields.io/badge/licence-GPL%20v3-blue.svg)](LICENSE)
[![Dolibarr](https://img.shields.io/badge/Dolibarr-18%E2%80%9325-263c5c.svg)](https://www.dolibarr.org)
[![PHP](https://img.shields.io/badge/PHP-%E2%89%A5%208.1-777bb4.svg)](https://www.php.net)
[![Dernière version](https://img.shields.io/github/v/release/momodemo333/emtvabe)](https://github.com/momodemo333/emtvabe/releases/latest)

**emtvabe** prépare la **déclaration périodique TVA belge** à partir des
factures que vous avez déjà dans Dolibarr ERP/CRM, produit le **fichier XML
Intervat** (validé contre le schéma officiel), le **relevé intracommunautaire**
et le **listing clients annuel**, et imprime les **mentions TVA belges** sur vos
factures.

Gratuit et libre (GPL v3). 🇬🇧 [Read in English](README.md)

> **Avertissement.** emtvabe aide à préparer vos déclarations TVA ; il ne
> remplace ni votre propre contrôle ni votre comptable. Vous restez
> responsable du classement de vos opérations, des montants déclarés et du
> dépôt. Ce projet n'est pas affilié au SPF Finances.

**Nederlands.** emtvabe bereidt de periodieke Belgische btw-aangifte voor op
basis van de facturen in Dolibarr, maakt het Intervat-XML-bestand aan, de
intracommunautaire opgave en de jaarlijkse klantenlisting, en drukt de
Belgische btw-vermeldingen af op uw facturen. De module is volledig vertaald in
het Nederlands.

## Pour qui ?

Les entreprises belges assujetties au **régime normal** qui facturent avec
Dolibarr et déposent des déclarations mensuelles ou trimestrielles — elles-mêmes
dans Intervat, ou par leur comptable, qui reçoit un dossier propre (XML, PDF
récapitulatif, CSV détaillé) au lieu de ressaisir chaque facture.

## Fonctionnalités

- **Déclaration périodique** (formulaire 625) : grilles 00 à 88, 54 à 64 et
  solde 71 / 72, calculées à partir des factures clients et fournisseurs
  validées, par mois ou par trimestre, avec l'échéance (le 25 pour les
  trimestriels, le 20 pour les mensuels, dates du calendrier officiel quand
  elles sont connues).
- **Classement automatique de chaque ligne** : taux belges 6 / 12 / 21 %,
  livraisons et services intracommunautaires, opérations triangulaires,
  exportations, services hors UE, autoliquidation du cocontractant (art. 20 AR
  n° 1), achats autoliquidés dans l'UE et hors UE, importations (avec ou sans
  autorisation ET 14000), TVA étrangère. La règle appliquée est affichée sur
  chaque ligne ; vous pouvez forcer le classement par facture ou par ligne.
- **TVA autoliquidée calculée** (grilles 55, 56, 57 et part déductible en 59)
  — Dolibarr ne la stocke pas.
- **Profils d'achat** : grille 81 (marchandises), 82 (services) ou 83
  (investissements) et part déductible (voiture 50 %, restaurant 0 %…), par
  ligne, produit ou fournisseur, avec un écran de masse des fournisseurs triés
  par montant.
- **Notes de crédit comme le veut le SPF Finances** : jamais compensées dans
  les grilles de sortie (48, 49, 64) ; déduites des grilles d'entrée avec
  report du négatif sur la déclaration suivante (84, 85, 63).
- **Alertes et contrôles** : les alertes bloquantes (vente à 0 % à un client
  belge sans motif, client UE sans numéro de TVA, taux inconnu, pays manquant…)
  empêchent le fichier ; les contrôles de cohérence d'Intervat sont signalés
  avant le dépôt.
- **Détail cliquable** de chaque grille jusqu'aux factures ; **ajustements
  tracés** (grille, montant signé, motif obligatoire, auteur) pour ce qui n'est
  pas une facture (TVA payée à la douane, révisions…).
- **Périodes gelées** : une fois déposée, la période est clôturée avec un
  instantané. Un document daté dans une période déposée va dans la première
  période ouverte ; un document déclaré qui change est signalé et converti en
  ajustements, puisqu'une déclaration ne se corrige plus après son échéance.
  Réouverture motivée ; tout est journalisé.
- **XML Intervat** de la déclaration, du relevé intracommunautaire (codes
  L / T / S, corrections de périodes antérieures) et du listing clients annuel
  (numéros de TVA belges, seuil de 250 €), chacun validé contre le **XSD
  officiel** embarqué avant le téléchargement.
- **Pour votre comptable** : PDF récapitulatif et CSV détaillé de chaque
  déclaration.
- **Mentions TVA belges sur les factures**, avec n'importe quel modèle PDF et
  sans modèle propre : « Autoliquidation / Btw verlegd », mention longue du
  cocontractant (art. 20 AR n° 1), livraison intracommunautaire exemptée,
  exportation, service hors UE, exemption art. 44, mention de rénovation à 6 %
  (texte légal), franchise. Textes français et néerlandais repris des textes
  légaux, modifiables.
- **Codes VATEX et facture électronique** : chaque ligne de vente reçoit la
  catégorie TVA et le code d'exonération (VATEX) que sa facture électronique
  doit porter, déduits de l'opération retenue. Les codes viennent du
  dictionnaire des taux du cœur (`einvoice_vatex`, Dolibarr 24+), de la table
  d'emPeppol ou de la correspondance d'emtvabe ; en Dolibarr 24+, un bouton
  remplit le dictionnaire.
- **Défaut par facture, surcharge par ligne** : un classement par défaut de la
  facture pour ses lignes à 0 % (les frais de port d'une livraison
  intracommunautaire suivent les biens), un classement forcé sur n'importe
  quelle ligne ; plusieurs motifs sur une facture impriment des mentions
  numérotées avec leur base.
- Français, néerlandais et anglais ; droits (consulter, préparer, clôturer,
  configurer) ; multi-société.

## Captures d'écran

| | |
|---|---|
| ![Grilles d'une déclaration trimestrielle](docs/screenshots/return-grids.png) | ![Détail d'une grille jusqu'aux factures](docs/screenshots/return-detail.png) |
| Grilles d'une déclaration trimestrielle | Détail d'une grille jusqu'aux factures |
| ![Onglet TVA belge d'une facture](docs/screenshots/invoice-tab.png) | ![Périodes de l'année](docs/screenshots/periods.png) |
| Onglet TVA belge d'une facture | Périodes de l'année |

## Installation

1. Téléchargez `module_emtvabe-x.y.z.zip` depuis la
   [dernière version](https://github.com/momodemo333/emtvabe/releases/latest)
   et installez-le dans **Accueil > Configuration > Modules > Déployer/installer
   un module externe**, ou décompressez-le dans `htdocs/custom/`.
   Avec Git : `git clone https://github.com/momodemo333/emtvabe.git htdocs/custom/emtvabe`.
   En production, préférez le zip : un clone place aussi `.git/` et `tests/`
   sous la racine web (`tests/` est fermé par un `.htaccess` sous Apache ;
   fermez `.git/` dans la configuration du serveur web).
2. Activez **TVA belge (emtvabe)** dans **Accueil > Configuration > Modules**
   (modules financiers).
3. Vérifiez **Accueil > Configuration > Société** : pays Belgique et numéro de
   TVA valide.
4. Dans la configuration du module, choisissez la périodicité (trimestrielle /
   mensuelle) et les options (ET 14000, régularisation des notes de crédit sur
   achats autoliquidés).
5. Donnez un profil d'achat à vos principaux fournisseurs (**Facturation > TVA
   belge > Profils d'achat des fournisseurs**).

Prérequis : Dolibarr 18 à 25 (voir [Compatibilité](#compatibilité)), PHP ≥ 8.1 avec l'extension `dom`,
MySQL ou MariaDB ; modules Factures et Tiers activés.

## Préparer une déclaration

1. Ouvrez **Facturation > TVA belge > Déclarations périodiques** puis la
   période.
2. Réglez les **alertes bloquantes** (onglet Alertes) : chacune renvoie à la
   facture, dont l'onglet **TVA belge** montre le classement de chaque ligne et
   permet de le forcer.
3. Vérifiez les grilles, ajoutez des ajustements au besoin, puis **téléchargez
   le XML Intervat** (onglet Fichiers) et déposez-le dans Intervat (ou envoyez
   le PDF et le CSV à votre comptable).
4. Après le dépôt, **clôturez la période** : elle est gelée, et la déclaration
   suivante reprend les documents tardifs, les modifications et les reports.

Les règles de classement et la grille de chaque opération sont décrites dans le
[guide d'utilisation](docs/USER-GUIDE.md) ([English](docs/USER-GUIDE-EN.md)).

## Compatibilité

Chaque version a été testée en installant le zip de la version sur une
instance, en activant le module, en lançant les tests d'intégration (dans une
transaction annulée : déclaration, XML Intervat validé contre le XSD, listings,
mentions sur le PDF, clôture et réouverture, codes VATEX), en contrôlant chaque
page du module, puis en le désinstallant.

| Dolibarr | PHP | Source des codes VATEX | Résultat (1.1.0) |
|---|---|---|---|
| 18.0.8 | 8.1 | correspondance d'emtvabe | ✅ 126 / 126 |
| 19.0.4 | 8.1 | table d'emPeppol + emtvabe | ✅ 126 / 126 |
| 20.0.4 | 8.2 | correspondance d'emtvabe | ✅ 128 / 128 |
| 21.0.1 | 8.1 | correspondance d'emtvabe | ✅ 128 / 128 |
| 22.0.4 | 8.1 | table d'emPeppol + emtvabe | ✅ 128 / 128 |
| 23.0.2 | 8.2 | table d'emPeppol + emtvabe (passage à la 24 simulé) | ✅ 128 / 128 |
| 24.0.0-beta | 8.2 | colonne du cœur `einvoice_vatex` | ✅ 125 / 125 |
| 25.0.0-beta | 8.3 | colonne du cœur `einvoice_vatex` | ✅ 125 / 125 |

Sur la 23.0.2, le test est une mise à jour 1.0.0 → 1.1.0 d'une installation existante (migration automatique). La 24.0.0 finale n'était pas disponible à la publication : testé sur la bêta. Le nombre de contrôles varie selon la version (modèles PDF présents, colonne VATEX du cœur ou simulation de son ajout).

## Limites connues

- Calcul à partir des **factures** (date de facture), pas du grand livre. Les
  opérations sans facture dans Dolibarr passent par des ajustements.
- **Non gérés** : assujetti mixte (prorata), unité TVA, régime de la marge,
  agences de voyages, régimes agricole et forfaitaire, OSS, déclaration
  spéciale 629, valeur en douane des importations (la facture du fournisseur
  sert de base ; ajustez au besoin), révisions de déduction des biens
  d'investissement, escompte belge, notes de frais.
- Les **factures de situation** sont reprises telles quelles, avec un
  avertissement.
- Les **factures abandonnées** sont écartées, comme dans les rapports TVA du
  cœur, avec un avertissement ; en droit belge, une facture validée s'annule
  par une note de crédit.
- Les documents tardifs sont suivis à partir de la **première période clôturée
  dans le module** : un document daté avant elle et validé plus tard n'est pas
  repris.
- **Échéances** : les dates officielles 2025-2026 sont embarquées ; les
  suivantes sont calculées (sans les jours fériés) et signalées « à vérifier ».
- Les **parts déductibles par défaut** des profils d'achat (voiture 50 %,
  restaurant 0 %) sont des valeurs courantes à confirmer avec votre comptable.
- La **mention de rénovation à 6 %** suit la rubrique XXXI du tableau A de l'AR
  n° 20 telle que modifiée en 2021-2022 ; aucun texte consolidé de l'AR n° 20
  n'est publié, les modifications ultérieures n'ont pas été vérifiées une à
  une. La mention de l'**opération triangulaire** cite la directive (articles
  141 et 197), faute de libellé légal imposé.
- Les fichiers XML sont validés contre le XSD officiel ; un premier envoi sur
  l'**environnement de test** d'Intervat est conseillé avant votre premier
  dépôt réel.
- Pas de dépôt direct par l'API Intervat (réservée aux éditeurs enregistrés) :
  vous déposez le fichier vous-même.

## Confidentialité

Le module ne fait aucun appel réseau de lui-même. Quand Dolibarr vérifie les
mises à jour (Configuration > Modules > « Vérifier les mises à jour », ou de
lui-même si `CHECKLASTVERSION_EXTERNALMODULE` est activé), il lit la dernière
version sur e-dem.com. Depuis la version 1.1.1, cette vérification des mises à jour
transmet des statistiques anonymes : version du module, de Dolibarr et de PHP
(majeure.mineure), mode production ou développement, et un identifiant
d'installation haché non réversible (SHA-256 de l'`instance_unique_id` de
Dolibarr, qui ne quitte jamais votre serveur). Aucun nom de société, e-mail,
adresse de votre Dolibarr, nom d'hôte ni chemin n'est transmis, et e-dem.com ne
conserve qu'un préfixe d'IP tronqué. Rien n'est envoyé en dehors d'une
vérification des mises à jour. Voir la
[politique de confidentialité d'e-dem.com](https://www.e-dem.com/fr/politique-confidentialite).

## Contribuer, support

Les tickets et les pull requests sont bienvenus : voir
[CONTRIBUTING.md](CONTRIBUTING.md). Failles de sécurité : voir
[SECURITY.md](SECURITY.md).

Support commercial, installation et développements sur mesure :
[E-dem](https://www.e-dem.com/fr/produits/emtvabe), intégrateur Dolibarr en
Belgique.

## Licence et auteur

GPL v3 ou ultérieure — voir [LICENSE](LICENSE).
Morgan Demoulin — [E-dem](https://www.e-dem.com/fr/produits/emtvabe).
Les schémas XML de `xsd/` sont publiés par le SPF Finances (voir
[xsd/README.md](xsd/README.md)).
