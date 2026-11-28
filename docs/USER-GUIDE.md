# emtvabe — guide d'utilisation

> emtvabe aide à préparer vos déclarations TVA ; vous et votre comptable restez
> responsables du classement, des montants et du dépôt. Module non affilié au
> SPF Finances.

## 1. Mise en route

1. **Société** (Accueil > Configuration > Société) : pays Belgique, numéro de
   TVA valide (contrôle modulo 97), e-mail et téléphone (repris dans les
   fichiers Intervat ; modifiables dans la configuration du module).
2. **Configuration du module** (Facturation > TVA belge > Configuration) :
   - régime : normal ou franchise (en franchise, pas de déclaration
     périodique ; la mention de franchise est imprimée et le listing clients
     reprend le chiffre d'affaires) ;
   - périodicité de la déclaration (initialisée depuis le réglage du cœur
     « Périodicité de déclaration TVA ») et du relevé intracommunautaire ;
   - autorisation **ET 14000** (TVA des importations reportée dans la
     déclaration) ;
   - **régularisation des notes de crédit sur achats autoliquidés** (grilles 61
     et 62 ; sinon la tolérance administrative s'applique quand la TVA était
     entièrement déductible) ;
   - impression des mentions TVA sur les factures.
3. **Profils d'achat** (onglet Profils d'achat) : grille et part déductible de
   chaque profil. Valeurs livrées, à confirmer avec votre comptable :

   | Profil | Grille | Part déductible |
   |---|---|---|
   | Marchandises, matières premières et auxiliaires | 81 | 100 % |
   | Services et biens divers | 82 | 100 % |
   | Biens d'investissement | 83 | 100 % |
   | Voiture : frais et carburant | 82 | 50 % |
   | Voiture : achat | 83 | 50 % |
   | Restaurant et réception | 82 | 0 % |
   | Non déductible | 82 | 0 % |
   | Hors déclaration (salaires, taxes, amendes…) | — | ligne ignorée |

   Le profil d'une ligne d'achat se choisit **sur la ligne** (onglet TVA belge
   de la facture fournisseur), **sur le produit** ou **sur le fournisseur**
   (champ « Profil d'achat TVA ») ; à défaut : marchandises pour une ligne de
   type produit, services pour une ligne de type service. Les factures
   fournisseurs ont rarement un produit : utilisez l'écran **Profils d'achat
   des fournisseurs**, trié par montant acheté.
4. **Fournisseurs étrangers qui facturent de la TVA** : indiquez sur leur fiche
   s'ils facturent une TVA étrangère (charge non déductible, valeur par
   défaut) ou la TVA belge (fournisseur identifié en Belgique).

## 2. Codes TVA et codes VATEX des lignes

Pour les ventes à 0 %, le module se fie d'abord au **code TVA** de la ligne
(dictionnaire des taux) : `INTRA`, `EXPORT`, `REVERSE`, `EXEMPT`. Ces codes
sont créés à l'activation s'ils manquent (mêmes valeurs que le module
emPeppol). Choisissez-les sur vos lignes à 0 % : la déclaration, les mentions
et la facture électronique en profitent.

Chaque code TVA peut aussi porter un **code VATEX** (code d'exonération de la
facture électronique, liste CEF : `VATEX-EU-IC`, `VATEX-EU-AE`, `VATEX-EU-G`,
`VATEX-EU-132`…). Le module le cherche, dans cet ordre :

1. la colonne **einvoice_vatex** du dictionnaire des taux (Dolibarr 24 et
   suivants : Configuration > Dictionnaires > Taux de TVA) ;
2. le **code d'exonération de la société** (Configuration > Société), pour les
   lignes à 0 % sans code d'un vendeur en régime de la franchise ;
3. la table de correspondance d'**emPeppol**, s'il est installé ;
4. la **correspondance d'emtvabe** (Configuration > Codes VATEX), modifiable.

Un code VATEX suffit donc à classer un code TVA que vous avez créé vous-même
(par exemple `0 % (AEX)` avec `VATEX-EU-AE` : cocontractant). En Dolibarr 24
et suivants, l'onglet **Codes VATEX** propose de reporter les codes connus
dans le dictionnaire, après aperçu : seuls les taux vides sont remplis. Pour
changer le motif d'un code déjà utilisé, créez plutôt un nouveau code : le
motif des anciennes factures serait recalculé.

## 3. Classement des ventes

Le premier cas qui s'applique l'emporte.

| # | Condition | Opération | Grilles |
|---|---|---|---|
| 1 | Ligne de titre ou sans montant ; avoir utilisé comme remise | hors déclaration | — |
| 2 | Classement forcé sur la **ligne** | celui choisi | — |
| 2 bis | Classement par défaut de la facture « Non déclaré » | hors déclaration | — |
| 3 | Taux 6, 12 ou 21 % | vente en Belgique | 01 / 02 / 03 + TVA en 54 |
| 3 bis | Autre taux | **alerte bloquante** (OSS ou erreur) | — |
| 3 ter | 0 %, **classement par défaut de la facture**, code TVA compatible ou vide | celui choisi | — |
| 4 | Code `INTRA` | livraison intracom (bien) / service intracom | 46 / 44 |
| 5 | Code `EXPORT` | exportation (bien) / service hors UE | 47 |
| 6 | Code `REVERSE` | client belge : cocontractant ; client UE : service intracom ; hors UE : 47 | 45 / 44 / 47 |
| 7 | Code `EXEMPT` | exemption art. 44 (avertissement) | 00 |
| 8 | 0 %, client UE avec numéro de TVA | livraison ou service intracom | 46 / 44 |
| 9 | 0 %, client UE sans numéro | **alerte bloquante** | — |
| 10 | 0 %, client hors UE | exportation ou service hors UE | 47 |
| 11 | 0 %, client belge sans code | **alerte bloquante** : choisissez (cocontractant, taux zéro, exemption, hors déclaration) | — |

**Défaut de la facture, surcharge par ligne.** Le classement par défaut de la
facture (onglet TVA belge) ne vaut que pour ses lignes à 0 % : une ligne taxée
garde toujours son taux. Il sert surtout quand une ligne suit une autre : les
frais de port d'une livraison intracommunautaire sont un service dans
Dolibarr, mais suivent la livraison des biens (grille 46, code L du relevé) si
la facture est classée « Livraison intracommunautaire ». Une ligne dont le
code TVA dit autre chose (ex. `EXEMPT` sur une facture intracommunautaire)
garde son code, avec un avertissement ; forcez-la sur la ligne si c'est voulu.
Un avoir sans classement propre reprend celui de la facture qu'il corrige.
Depuis la version 1.1.0, ce défaut ne touche plus les lignes taxées : la
configuration liste les factures des périodes non clôturées concernées.

Autres classements possibles par forçage : taux zéro belge (00), opération
triangulaire ABC (46, code T du relevé).

**Notes de crédit délivrées** (avoirs) : jamais déduites des grilles 01 à 47.
Base en **49** (ou **48** si l'opération d'origine était en 44 ou 46), TVA en
**64**.

**Lignes négatives dans une facture ordinaire** (remise, déduction d'un
acompte) : elles réduisent la base de cette facture (art. 28, 2° du Code) et
nettent les mêmes grilles ; elles ne vont pas en 49. Une facture d'acompte est
déclarée à sa date ; la facture finale qui la déduit ne déclare que le solde.

## 4. Classement des achats

| # | Condition | Opération | Grilles (G = grille du profil, d = part déductible) |
|---|---|---|---|
| 1 | Classement forcé | celui choisi | — |
| 2 | Profil « Hors déclaration » | ignoré | — |
| 3 | Fournisseur belge, TVA facturée | achat avec TVA belge | G += HT + (1−d) × TVA ; 59 += d × TVA |
| 4 | Fournisseur belge, 0 %, autoliquidation (case de la facture ou code `REVERSE`) | cocontractant | G ; 87 += HT ; 56 += TVA calculée ; 59 += d × TVA calculée |
| 5 | Fournisseur belge, 0 % | achat sans TVA (avertissement sauf code `EXEMPT`) | G += HT |
| 6 | Fournisseur étranger avec TVA | TVA étrangère (charge) ou TVA belge selon la fiche | G += TTC, ou comme le cas 3 |
| 7 | Fournisseur UE, 0 %, bien | acquisition intracom | G ; 86 ; 55 ; 59 |
| 8 | Fournisseur UE, 0 %, service | service intracom reçu | G ; 88 ; 55 ; 59 |
| 9 | Fournisseur hors UE, 0 %, service | service hors UE | G ; 87 ; 56 ; 59 |
| 10 | Fournisseur hors UE, 0 %, bien | importation : avec ET 14000 → 87, 57, 59 ; sinon base en G et avertissement (ajoutez la TVA payée à la douane en 59 par un ajustement) | |
| — | Pays du fournisseur inconnu | **alerte bloquante** | — |

**TVA autoliquidée** : Dolibarr ne la stocke pas (lignes à 0 %) ; le module la
calcule au taux forcé sur la ligne, sinon au taux du produit, sinon au taux du
profil, sinon à **21 %**.

**Notes de crédit reçues** : déduites de la grille du profil (et de 86, 87 ou
88), et reprises en **85** (ou **84** pour 86 et 88) avec la TVA en **63**. Une
grille qui deviendrait négative est mise à zéro et le reste est **reporté** sur
la déclaration suivante. Sur un achat autoliquidé, la TVA d'origine n'est pas
diminuée : sans option, rien n'est régularisé (tolérance quand la TVA était
entièrement déductible) ; avec l'option, ou si la déduction était partielle,
régularisation en 61 et 62.

## 5. Arrondis

Les montants des lignes sont sommés tels qu'enregistrés, puis **arrondis une
seule fois par grille** ; 71 et 72 sont calculés sur les grilles arrondies.
La grille 54 reprend la TVA facturée (pas base × taux).

## 6. Déclarer

1. **Facturation > TVA belge > Déclarations périodiques**, choisissez la
   période.
2. Onglet **Alertes** : les alertes bloquantes empêchent le fichier XML. Chaque
   alerte renvoie à la facture (onglet TVA belge) pour corriger ou forcer le
   classement. Les avertissements (contrôles d'Intervat, achats belges sans
   TVA, fournisseurs étrangers avec TVA…) sont à vérifier.
3. Onglet **Détail** : toutes les lignes retenues, filtrables par grille, avec
   la règle appliquée.
4. Onglet **Ajustements** : grille, montant signé, motif obligatoire. Pour la
   TVA payée à la douane, les révisions, les opérations hors Dolibarr.
5. Onglet **Fichiers** : demande de remboursement (si 72), listing clients
   néant (dernière période de l'année), **XML Intervat**, PDF et CSV pour le
   comptable. Dans Intervat : Déposer > fichier XML, puis « Signer et
   soumettre ». Le nom du fichier est sans accent (`TVA_BE0123456749_2026Q4.xml`).
6. Après le dépôt, **Clôturer la période** (bouton de l'onglet Grilles),
   avec la référence de l'accusé de réception si vous l'avez.

## 7. Après la clôture

- La période est **gelée** : un instantané garde chaque ligne déclarée.
- Une facture validée plus tard avec une date dans une période déposée est
  reprise dans la **première période ouverte** (badge « Tardif »).
- Si une facture déjà déclarée change (montant, classement, suppression,
  remplacement), l'onglet **Alertes** de la première période ouverte affiche
  l'écart par grille ; le bouton « Reporter les écarts en ajustements » crée
  les ajustements correspondants. Une grille de sortie ou de taxe n'est jamais
  diminuée : une base de sortie en baisse va en 49 (48 pour 44 et 46), une
  taxe due en baisse va en 62, une déduction en baisse va en 61. Ces
  ajustements de régularisation ne se suppriment pas un à un : rouvrez la
  déclaration d'origine si nécessaire. Le relevé intracommunautaire de la
  période reprend les lignes de correction correspondantes. Une période avec des écarts non reportés ne
  peut pas être clôturée.
- Les reports négatifs des grilles 81 à 88 passent à la période suivante.
- **Rouvrir** une période (seulement la dernière clôturée) demande un motif.
  Après l'échéance, seul un administrateur peut rouvrir (une déclaration ne
  peut plus être remplacée après l'échéance). Le XML d'une déclaration rouverte
  porte la référence Intervat de la déclaration remplacée, si vous l'avez
  saisie. Les régularisations qu'elle avait reportées dans la période suivante
  sont supprimées, puisqu'elle est recalculée.

## 8. Relevé intracommunautaire

**Facturation > TVA belge > Relevé intracommunautaire** : une ligne par client
et par code (L livraisons, T triangulaires, S services). Un avoir sur une
facture d'une période antérieure, ou une facture tardive, devient une ligne de
correction avec la période corrigée. Pas de relevé néant. Le préfixe du pays
vient du numéro de TVA (Grèce : `EL`).

## 9. Listing clients annuel

**Facturation > TVA belge > Listing clients annuel** : clients ayant un numéro
de TVA belge, total de l'année de plus de 250 € HTVA (un client ayant un avoir
sur une année antérieure est toujours repris). Les clients belges
professionnels sans numéro de TVA au-delà de 250 € sont signalés. Échéance :
31 mars de l'année suivante. Si vous n'avez aucun client à reprendre, cochez
« listing clients néant » dans la dernière déclaration de l'année.

## 10. Mentions sur les factures

Ajoutées en bas de la facture PDF, quel que soit le modèle, dans la langue du
client :

| Cas | Mention (français) |
|---|---|
| Cocontractant, travaux immobiliers | « Autoliquidation : En l'absence de contestation par écrit… » (art. 20, § 3 AR n° 1) |
| Service intracommunautaire | « Autoliquidation - art. 21, § 2 du Code de la TVA… » (art. 5, § 1er, 9° bis AR n° 1 ; NL : « Btw verlegd ») |
| Livraison intracommunautaire | « Livraison intracommunautaire exemptée - art. 39bis du Code de la TVA… » |
| Exportation | « Exportation exemptée - art. 39 du Code de la TVA » |
| Service hors UE | « Prestation de services non soumise à la TVA belge - art. 21, § 2 » |
| Exemption art. 44 | « Exemption de TVA - art. 44 du Code de la TVA » |
| Rénovation à 6 % (à choisir sur la facture) | « Taux de TVA : En l'absence de contestation par écrit… » (AR n° 20, tableau A, rubrique XXXI) |
| Franchise | « Régime particulier de la franchise de taxe » (art. 5, § 1er, 10° quater AR n° 1) |

Quand une facture porte **plusieurs motifs** (par exemple une livraison et
un service intracommunautaires), chaque mention est numérotée et donne la base
qu'elle couvre : « (1) Base 4 200,00 € — Livraison intracommunautaire… »,
comme l'art. 5, § 1er, 8° de l'AR n° 1 le demande. Une facture à un seul motif
garde sa mention seule. La facture électronique n'admet qu'un motif
d'exonération par catégorie : deux motifs d'exemption différents sur une même
facture donnent un avertissement.

L'onglet **TVA belge** montre aussi, pour chaque ligne, la catégorie TVA et le
code VATEX que la facture électronique doit porter, déduits du classement
retenu (un service intracommunautaire est en catégorie AE).

Les textes sont modifiables (Configuration > Mentions sur facture). Rien n'est
écrit en base : la mention est recalculée à chaque génération du PDF.
L'onglet **TVA belge** de la facture montre la mention qui sera imprimée.
