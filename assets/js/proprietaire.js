// LOT 5 : espace propriétaire. Carrousel des logements (doigt = défilement natif, flèches, clavier),
// visionneuse de photos, puces de jour du formulaire. Sans JavaScript, tout reste utilisable.
const reduit = () => matchMedia('(prefers-reduced-motion: reduce)').matches;

function initCarrousel(c) {
  const liste = c.querySelector('[data-diapos]');
  const diapos = [...liste.children];
  if (diapos.length < 2) return;
  const prec = c.querySelector('[data-prec]'), suiv = c.querySelector('[data-suiv]');
  const pos = c.querySelector('[data-pos]'), points = [...c.querySelectorAll('.pr-points span')];
  let actif = 0;
  const aller = (i) => {
    i = Math.max(0, Math.min(diapos.length - 1, i));
    liste.scrollTo({ left: diapos[i].offsetLeft - diapos[0].offsetLeft, behavior: reduit() ? 'auto' : 'smooth' });
  };
  const maj = (i) => {
    actif = i;
    if (pos) pos.textContent = String(i + 1);
    points.forEach((p, n) => p.classList.toggle('actif', n === i));
    diapos.forEach((d, n) => d.classList.toggle('pr-diapo--active', n === i));
    if (prec) prec.disabled = i === 0;
    if (suiv) suiv.disabled = i === diapos.length - 1;
  };
  // Diapositive visible : celle dont le bord gauche est le plus proche (calcul léger, au plus une fois par image).
  let attente = 0;
  liste.addEventListener('scroll', () => {
    if (attente) return;
    attente = requestAnimationFrame(() => {
      attente = 0;
      const x = liste.scrollLeft;
      let mieux = 0;
      diapos.forEach((d, n) => { if (Math.abs(d.offsetLeft - diapos[0].offsetLeft - x) < Math.abs(diapos[mieux].offsetLeft - diapos[0].offsetLeft - x)) mieux = n; });
      if (mieux !== actif) maj(mieux);
    });
  }, { passive: true });
  prec?.addEventListener('click', () => aller(actif - 1));
  suiv?.addEventListener('click', () => aller(actif + 1));
  liste.addEventListener('keydown', (e) => {
    if (e.target !== liste) return;
    if (e.key === 'ArrowRight') { e.preventDefault(); aller(actif + 1); }
    if (e.key === 'ArrowLeft') { e.preventDefault(); aller(actif - 1); }
  });
  maj(0);
}

function initVisionneuse() {
  const d = document.getElementById('pr-visionneuse');
  if (!d) return;
  const img = d.querySelector('[data-grande]'), leg = d.querySelector('[data-legende-grande]');
  let source = null;
  document.querySelectorAll('[data-photo]').forEach((b) => b.addEventListener('click', () => {
    source = b;
    img.src = b.dataset.photo; img.alt = b.dataset.legende || ''; leg.textContent = b.dataset.legende || '';
    d.showModal();
  }));
  d.querySelector('[data-fermer-photo]').addEventListener('click', () => d.close());
  d.addEventListener('click', (e) => { if (e.target === d) d.close(); });
  d.addEventListener('close', () => source?.focus());
}

function initJours() {
  document.querySelectorAll('[data-jours]').forEach((g) => {
    const champ = document.getElementById(g.dataset.jours);
    if (!champ) return;
    const boutons = [...g.querySelectorAll('button[data-date]')];
    const maj = () => boutons.forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.date === champ.value)));
    boutons.forEach((b) => b.addEventListener('click', () => { champ.value = b.dataset.date; champ.dispatchEvent(new Event('change', { bubbles: true })); maj(); }));
    champ.addEventListener('change', maj);
    g.hidden = false;
    maj();
  });
}

document.querySelectorAll('[data-carrousel-pr]').forEach(initCarrousel);
initVisionneuse();
initJours();

// Filtre de l'historique : la liste se met à jour dès qu'on choisit un logement (le bouton reste sans JavaScript).
document.querySelectorAll('select[data-envoi-auto]').forEach((s) => s.addEventListener('change', () => s.form.requestSubmit()));
