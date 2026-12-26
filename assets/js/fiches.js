// LOT 7, choix 7.1 B : listes en cartes. Recherche, filtres, tri et pages côté navigateur
// (les listes concernées restent petites : quelques centaines de cartes au plus, déjà rendues par le serveur).
// Sans JavaScript, toutes les cartes restent visibles et les actions fonctionnent.
const PAR_PAGE = 24;
const sansAccents = (s) => s.toLocaleLowerCase('fr').normalize('NFD').replace(/[̀-ͯ]/g, '');

function initListe(outils) {
  const liste = document.getElementById(outils.dataset.fichesOutils);
  if (!liste) return;
  const cartes = [...liste.querySelectorAll(':scope > [data-fiche]')];
  const recherche = outils.querySelector('[data-f-recherche]');
  const filtres = [...outils.querySelectorAll('[data-f-filtre]')];
  const tri = outils.querySelector('[data-f-tri]');
  const compte = outils.querySelector('[data-f-compte]');
  const vide = liste.parentElement.querySelector('[data-fiches-vide]');
  const plus = document.createElement('button');
  plus.type = 'button';
  plus.className = 'btn btn--secondaire fiches-plus';
  liste.after(plus);
  const textes = new Map(cartes.map((c) => [c, sansAccents(c.textContent + ' ' + (c.dataset.texte || ''))]));
  let montrees = PAR_PAGE;

  const appliquer = (garderPage = false) => {
    if (!garderPage) montrees = PAR_PAGE;
    const q = sansAccents(recherche.value.trim());
    const ok = cartes.filter((c) => (!q || textes.get(c).includes(q))
      && filtres.every((f) => !f.value || (c.dataset['f' + f.dataset.fFiltre] || '').split(' ').includes(f.value)));
    if (tri) {
      const cle = 't' + tri.value.replace(/^-/, '');
      const sens = tri.value.startsWith('-') ? -1 : 1;
      ok.sort((a, b) => sens * String(a.dataset[cle] || '').localeCompare(String(b.dataset[cle] || ''), 'fr', { numeric: true }));
      ok.forEach((c) => liste.append(c));
    }
    cartes.forEach((c) => { c.hidden = true; });
    ok.slice(0, montrees).forEach((c) => { c.hidden = false; });
    compte.textContent = ok.length === cartes.length ? `${ok.length} au total` : `${ok.length} sur ${cartes.length}`;
    const reste = ok.length - montrees;
    plus.hidden = reste <= 0;
    plus.textContent = `Afficher ${Math.min(reste, PAR_PAGE)} de plus (${reste} restantes)`;
    if (vide) vide.hidden = ok.length > 0;
  };
  // Le nom de la clé dataset : data-f-role → dataset.fRole ; data-t-nom → dataset.tNom.
  filtres.forEach((f) => { f.dataset.fFiltre = f.dataset.fFiltre.charAt(0).toUpperCase() + f.dataset.fFiltre.slice(1); });
  if (tri) [...tri.options].forEach((o) => { o.value = o.value.replace(/^(-?)(.)/, (m, s, l) => s + l.toUpperCase()); });

  let attente;
  recherche.addEventListener('input', () => { clearTimeout(attente); attente = setTimeout(() => appliquer(), 120); });
  filtres.forEach((f) => f.addEventListener('change', () => appliquer()));
  tri?.addEventListener('change', () => appliquer());
  plus.addEventListener('click', () => {
    const avant = montrees;
    montrees += PAR_PAGE; appliquer(true);
    // Le focus va sur la première carte ajoutée, pour continuer au clavier sans repartir du haut.
    [...liste.querySelectorAll(':scope > [data-fiche]:not([hidden])')][avant]?.querySelector('a, button, summary')?.focus();
  });
  outils.hidden = false;
  appliquer();
}

document.querySelectorAll('[data-fiches-outils]').forEach(initListe);
