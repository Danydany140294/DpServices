# Score des prospects

Le score va de 0 à 100. Il sert à classer les prospects : 80 et plus en rouge (priorité), 50 et plus en orange, 20 et plus en jaune.
Calcul : `src/Service/ScoringService.php`. Le détail apparaît sur la fiche du prospect, dans le bloc « Détail du score » sous la jauge.

| Critère | Points |
|---|---|
| Catégorie, selon le premier mot trouvé dans son nom (voir le tableau suivant) | 0 à 50 |
| Note Google de 4,5 ou plus | +10 |
| Avis Google : 50 à 99 | +10 |
| Avis Google : 100 et plus | +20 |
| Site web renseigné | +10 |
| Ville de la zone (liste réglée dans Paramètres) | +10 |

Le total est plafonné à 100.

**Depuis décembre 2026 (SUITE B3)**, les points ci-dessus sont les valeurs par défaut : ils se règlent dans Paramètres (`company_settings.score_reglages`, route `/acquisition/score/reglages`), de 0 à 100 chacun. Aucune ville n'est écrite dans le code : la migration `Version20261230100000` a recopié Montpellier, Nîmes, Sète, Béziers et Perpignan, pour que rien ne change tout seul. Sans aucune ville réglée, le critère vaut 0 et la fiche le dit.

`LeadCategory::scoreBonus` n'est pas utilisé (décision B3 : un seul endroit pour régler les points). La colonne reste en base.

Points de catégorie : le nom de la catégorie est lu dans l'ordre du tableau, et le premier mot trouvé l'emporte.

| Mot dans le nom | Points | Exemple de catégorie |
|---|---|---|
| Airbnb | 50 | Conciergerie Airbnb |
| locative | 30 | Gestion locative |
| immobilière | 20 | Agence immobilière |
| saisonnière | 20 | Location saisonnière |
| Hôtellerie | 20 | Hôtellerie |
| professionnel | 15 | Ménage professionnel |
| particulier | 10 | Ménage particulier |
| (aucun) | 0 | Services immobiliers (« immobiliers » ≠ « immobilière ») |

## Ville

La ville est comparée **sans accents, sans majuscules et sans espaces autour**. « Nîmes », « Nimes », « NÎMES » et « nimes » donnent donc le même score.
Avant la correction de décembre 2026 (point E29), il fallait l'accent : « Nîmes » comptait, mais pas « Nimes », « NÎMES », « Sete » ni « Beziers ».

## Recalculer

Le score est enregistré au moment de l'import ou de la recherche automatique. Après un changement de règle, utiliser le bouton « Recalculer tous les scores » dans la liste des prospects. Avant, `/acquisition/score/apercu-recalcul` dit combien de scores changeraient, avec les plus gros écarts, sans rien enregistrer.
La fiche signale quand le score enregistré diffère du calcul actuel.

## À décider

- Chaque catégorie a un champ « bonus de score » (`LeadCategory::scoreBonus`) en base, **qui n'est pas utilisé**. Les points viennent du tableau fixe ci-dessus. Les deux ne concordent pas :

  | Catégorie | `scoreBonus` | Points réels |
  |---|---|---|
  | Location saisonnière | 25 | 20 |
  | Hôtellerie | 35 | 20 |
  | Services immobiliers | 15 | 0 |
  | Ménage professionnel | 40 | 15 |
  | Ménage particulier | 20 | 10 |

  Choisir l'une des deux sources. Rien n'a été changé.
