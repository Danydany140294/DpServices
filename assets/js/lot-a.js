// Partie A (27/12/2026) : bandeau partagé (A4) et « Votre logement est prêt » (A3).
// Le serveur décide de tout (ménages du propriétaire, une seule fois par ménage) ; ce fichier n'affiche que ce qu'il reçoit.

// A4 : au défilement de l'accueil, la fine ligne du haut reprend l'information utile du bandeau.
const bandeau = document.querySelector('[data-bandeau]');
const ligne = document.querySelector('[data-entete-titre]');
const mini = bandeau?.querySelector('template[data-bandeau-mini]');
if (bandeau && ligne && mini && 'IntersectionObserver' in window) {
  const titre = ligne.textContent;
  const info = mini.content.textContent.trim();
  new IntersectionObserver(([e]) => { ligne.textContent = e.isIntersecting ? titre : info; }, { threshold: 0 }).observe(bandeau);
}

// A3 : ouverture plein écran, une seule fois par ménage (retenu par le serveur, même sur un autre appareil).
const pret = document.querySelector('dialog[data-pret]');
if (pret && typeof pret.showModal === 'function') {
  const marquer = () => {
    const corps = new URLSearchParams();
    corps.set('_token', pret.dataset.vuToken);
    pret.dataset.vuIds.split(',').filter(Boolean).forEach((id) => corps.append('ids[]', id));
    return fetch(pret.dataset.vuUrl, { method: 'POST', body: corps, credentials: 'same-origin', keepalive: true, headers: { 'X-Requested-With': 'XMLHttpRequest' } }).catch(() => {});
  };
  pret.showModal();
  // Retenu dès l'affichage : fermer l'onglet ne la fera pas revenir.
  marquer();
  const fermer = () => { pret.close(); document.querySelector('[data-pret-carte] a')?.focus(); };
  pret.querySelector('[data-pret-plus-tard]')?.addEventListener('submit', (e) => { e.preventDefault(); fermer(); });
  pret.addEventListener('cancel', (e) => { e.preventDefault(); fermer(); });
}

// A5 (maquette A3 b, seulement à la fin d'une mission) : quelques points dorés, une fois, coupés si le téléphone
// demande moins d'animations. Purement décoratif : rien ne bloque un bouton.
if (document.querySelector('[data-fete]') && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
  const fete = document.createElement('div');
  fete.className = 'fete'; fete.setAttribute('aria-hidden', 'true');
  for (let i = 0; i < 18; i++) {
    const p = document.createElement('i');
    const angle = (i / 18) * Math.PI * 2; const d = 70 + (i % 3) * 30;
    p.style.setProperty('--x', `${Math.round(Math.cos(angle) * d)}px`);
    p.style.setProperty('--y', `${Math.round(Math.sin(angle) * d - 30)}px`);
    p.style.animationDelay = `${(i % 4) * 40}ms`;
    fete.appendChild(p);
  }
  document.body.appendChild(fete);
  setTimeout(() => fete.remove(), 1400);
}
