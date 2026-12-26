# Contrôle de largeur (mobile)

Vérifie qu'aucune page ne déborde ni ne glisse de côté, en 320, 360, 390 et 430 px, avec Chrome **et** WebKit
(le moteur de Safari), plus en 390 px : menu ouvert, notifications ouvertes, fenêtre ouverte, clavier affiché,
texte agrandi. Les pages sont dans `pages.json` : ajoutez-y chaque nouvelle page.

Playwright s'installe **hors du dépôt** (jamais dans `package.json`) :

```powershell
mkdir $env:TEMP\pw; cd $env:TEMP\pw; npm.cmd init -y; npm.cmd i playwright@1; npx.cmd playwright install chromium webkit
```

Puis, avec le serveur de test local (base jetable, jamais la production) :

```powershell
$env:NODE_PATH="$env:TEMP\pw\node_modules"; $env:CONTROLE_MDP="<mot de passe des comptes de démo>"; node tools/controle-largeur/controle-largeur.cjs
```

Rapport : `var/audit/largeur/rapport.txt` (captures des échecs à côté). Code de sortie 1 s'il y a un échec.
La mission `MISSION` (49 par défaut) doit appartenir à un propriétaire au nom et à l'e-mail très longs.
