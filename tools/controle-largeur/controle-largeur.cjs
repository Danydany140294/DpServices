// Contrôle automatique « la page ne flotte jamais de côté » (A2, 27/12/2026).
// Lance Chrome ET WebKit (moteur de Safari) via Playwright, INSTALLÉ HORS DU DÉPÔT :
//   NODE_PATH=<dossier>/node_modules  CONTROLE_MDP=<mot de passe des comptes de démo>  node tools/controle-largeur/controle-largeur.cjs
// Variables : BASE (défaut http://127.0.0.1:8010, jamais la production), MISSION (id de la mission de test),
//   ROLES (liste séparée par des virgules), SORTIE (dossier du rapport, défaut var/audit/largeur).
// Pour chaque page : 320, 360, 390, 430 px ; puis en 390 px : menu ouvert, cloche ouverte, fenêtre (dialog) ouverte,
// clavier affiché (champ actif, hauteur 420 px), texte agrandi (zoom 125 %).
// Échec si : la page glisse de côté (scrollX > 0 après un défilement forcé), scrollWidth > largeur, élément visible
// hors de l'écran sans cadre qui défile, ou overflow-x « hidden » posé sur html/body (cache-misère interdit).
const fs = require('fs'); const path = require('path');
const { chromium, webkit } = require('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8010';
if (/dpservices|https:\/\/(?!localhost|127)/i.test(BASE)) { console.error('Refusé : uniquement un serveur local de test.'); process.exit(2); }
const MDP = process.env.CONTROLE_MDP || ''; const MISSION = process.env.MISSION || '49';
const SORTIE = process.env.SORTIE || path.join(__dirname, '..', '..', 'var', 'audit', 'largeur');
const config = JSON.parse(fs.readFileSync(path.join(__dirname, 'pages.json'), 'utf8'));
const ROLES = (process.env.ROLES || Object.keys(config).filter(k => !k.startsWith('_')).join(',')).split(',');
const LARGEURS = [320, 360, 390, 430];

const MESURE = () => {
  const W = document.documentElement.clientWidth; const y = scrollY;
  window.scrollTo(99999, y); const sx = scrollX; window.scrollTo(0, y);
  const pb = [];
  if (sx > 0) pb.push(`la page glisse de côté de ${sx} px`);
  const sw = document.documentElement.scrollWidth; if (sw > W + 1) pb.push(`page plus large : ${sw} > ${W}`);
  for (const el of [document.documentElement, document.body]) { const o = getComputedStyle(el).overflowX; if (o === 'hidden' || o === 'clip') pb.push(`overflow-x:${o} sur ${el.tagName} (interdit)`); }
  const cadre = (el) => { for (let p = el.parentElement; p && p !== document.body && p !== document.documentElement; p = p.parentElement) { const s = getComputedStyle(p); if (['auto', 'scroll', 'hidden', 'clip'].includes(s.overflowX)) return true; } return false; };
  const vus = new Set();
  for (const el of document.body.querySelectorAll('*')) {
    const r = el.getBoundingClientRect(); if (!r.width || !r.height) continue;
    if (r.right <= W + 1 && r.left >= -1) continue;
    const s = getComputedStyle(el); if (s.visibility === 'hidden' || s.display === 'none' || +s.opacity === 0) continue;
    if (el.closest('[hidden],[inert],[aria-hidden="true"],.visuellement-cache,.sr-only')) continue;
    if (s.position === 'fixed' && (r.right <= 0 || r.left >= W)) continue; // volet fermé hors écran
    if (cadre(el)) continue;
    const nom = el.tagName.toLowerCase() + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '');
    if (vus.has(nom)) continue; vus.add(nom); pb.push(`déborde : ${nom} (${Math.round(r.left)}→${Math.round(r.right)})`);
    if (vus.size >= 6) break;
  }
  return pb;
};

async function connecter(page, email) {
  await page.goto(BASE + '/login'); await page.fill('#email', email); await page.fill('#password', MDP);
  await Promise.all([page.waitForNavigation().catch(() => {}), page.click('button[type=submit]')]);
}
async function preparer(page, url) {
  const [chemin, ancre] = url.replace('{mission}', MISSION).split('#');
  const rep = await page.goto(BASE + chemin, { waitUntil: 'load' }); await page.waitForTimeout(150);
  if (ancre === 'erreur') { await page.fill('#email', 'personne@exemple.test'); await page.fill('#password', 'mauvais'); await Promise.all([page.waitForNavigation().catch(() => {}), page.click('button[type=submit]')]); }
  if (ancre === 'envoyer-vide') { await page.evaluate(() => { const f = document.querySelector('main form[method="post"], form[name]'); if (f) { f.noValidate = true; f.querySelectorAll('[required]').forEach(i => i.required = false); } }); const b = page.locator('main form button[type=submit]').last(); if (await b.count()) await Promise.all([page.waitForLoadState('load'), b.click()]).catch(() => {}); }
  return rep ? rep.status() : 0;
}
const SCENARIOS = {
  // Fenêtre modale ouverte : le reste de la page est volontairement inaccessible, ces deux cas ne s'appliquent pas.
  'menu ouvert': async (p) => { if (await p.evaluate(() => !!document.querySelector('dialog:modal'))) return false; const l = p.locator('a[aria-controls="volet-menu"]:visible').first(); if (!(await l.count())) return false; try { await l.click({ timeout: 3000 }); } catch { return 'le bouton Menu est caché par un autre élément (clic impossible)'; } await p.waitForTimeout(450); return true; },
  'cloche ouverte': async (p) => { if (await p.evaluate(() => !!document.querySelector('dialog:modal'))) return false; const l = p.locator('button[aria-controls="cloche"]:visible').first(); if (!(await l.count())) return false; try { await l.click({ timeout: 3000 }); } catch { return 'le bouton des notifications est caché par un autre élément'; } await p.waitForTimeout(450); return true; },
  'fenêtre ouverte': async (p) => p.evaluate(() => { const d = document.querySelector('dialog'); if (!d) return false; d.showModal(); return true; }),
  'clavier affiché': async (p) => { const c = p.locator('main input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]):visible, main textarea:visible').first(); if (!(await c.count())) return false; await p.setViewportSize({ width: 390, height: 420 }); await c.focus(); await p.waitForTimeout(250); return true; },
  'texte agrandi 125 %': async (p) => { await p.evaluate(() => { document.documentElement.style.zoom = '1.25'; }); await p.waitForTimeout(250); return true; },
};

(async () => {
  fs.mkdirSync(SORTIE, { recursive: true }); try { fs.unlinkSync(path.join(SORTIE, 'en-cours.txt')); } catch {}
  const lignes = []; let echecs = 0; let total = 0;
  const MOTEURS = (process.env.MOTEURS || 'chrome,webkit').toLowerCase().split(',');
  for (const [nomMoteur, moteur] of [['Chrome', chromium], ['WebKit', webkit]].filter(([n]) => MOTEURS.includes(n.toLowerCase()))) {
    let nav = await moteur.launch();
    for (const role of ROLES) {
      const r = config[role]; if (!r) continue;
      // Si le navigateur ferme la page (plantage de WebKit), on rouvre une page et on se reconnecte.
      let ctx = null; let page = null;
      const ouvrir = async (largeur = 390) => { if (ctx) await ctx.close().catch(() => {}); if (!nav.isConnected()) nav = await moteur.launch(); ctx = await nav.newContext({ viewport: { width: largeur, height: 844 }, deviceScaleFactor: 2, hasTouch: true, isMobile: nomMoteur === 'Chrome', locale: 'fr-FR', timezoneId: 'Europe/Paris' }); page = await ctx.newPage(); if (r.email) await connecter(page, r.email); };
      if (!nav.isConnected()) nav = await moteur.launch();
      await ouvrir();
      const SEULS = (process.env.SEULS || '').split(',').filter(Boolean);
      if (SEULS.length && !SEULS.some(s => s.split(':')[0] === role)) { await ctx.close().catch(() => {}); continue; }
      for (const [nom, url] of Object.entries(r.pages).filter(([n]) => !SEULS.length || SEULS.includes(role + ':' + n))) {
        const essais = LARGEURS.map(w => [w, null]).concat(Object.keys(SCENARIOS).map(s => [390, s]));
        for (const [w, scen] of essais) {
          let statut = 0; let pb = []; let sansObjet = false;
          for (let tentative = 1; tentative <= 3; tentative++) {
            try {
              if (page.isClosed() || !nav.isConnected()) { if (!nav.isConnected()) nav = await moteur.launch(); await ouvrir(); }
              if (page.viewportSize()?.width !== w) await page.setViewportSize({ width: w, height: 844 });
              statut = await preparer(page, url);
              const r = scen ? await SCENARIOS[scen](page) : true;
              if (r === false) { sansObjet = true; break; }
              pb = await page.evaluate(MESURE);
              if (typeof r === 'string') pb.unshift(r);
              break;
            } catch (e) {
              pb = ['contrôle impossible : ' + String(e.message).split(String.fromCharCode(10))[0]];
              // Plantage du navigateur (pas de la page testée) : on relance tout et on réessaie.
              if (!/crash|closed/i.test(e.message)) break;
              await nav.close().catch(() => {}); nav = await moteur.launch(); ctx = null; await ouvrir(w).catch(() => {});
            }
          }
          if (sansObjet) continue;
          total++;
          const etiquette = `${nomMoteur} · ${role} · ${nom} · ${w} px${scen ? ' · ' + scen : ''}${statut >= 400 ? ' · HTTP ' + statut : ''}`;
          if (pb.length) { echecs++; lignes.push(`ÉCHEC ${etiquette}\n    ${pb.join('\n    ')}`); await page.screenshot({ path: path.join(SORTIE, `${nomMoteur}-${role}-${nom}-${w}${scen ? "-" + scen.replace(/[^a-z]/gi, "") : ""}.png`) }).catch(() => {}); }
          else lignes.push(`ok    ${etiquette}`);
          fs.appendFileSync(path.join(SORTIE, 'en-cours.txt'), lignes[lignes.length - 1] + String.fromCharCode(10));
        }
      }
      await ctx.close().catch(() => {});
    }
    await nav.close().catch(() => {});
  }
  const texte = `Contrôle de largeur — ${new Date().toLocaleString('fr-FR')} — ${total} essais, ${echecs} échec(s)\n` + lignes.join('\n');
  fs.writeFileSync(path.join(SORTIE, 'rapport.txt'), texte);
  console.log(texte.split('\n').filter(l => !l.startsWith('ok')).join('\n'));
  process.exit(echecs ? 1 : 0);
})();
