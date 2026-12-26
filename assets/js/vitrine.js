// LOT 8 : vitrine publique. Apparition douce des sections et ouverture des arches (sauf si le téléphone
// demande moins d'animations), curseur « avant / après », et message du formulaire mis en avant.
// Sans script, tout reste visible et utilisable (le curseur est un vrai champ « range »).
const page = document.querySelector('[data-vitrine]');
if (page) {
  page.classList.add('js');
  const moins = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const elements = page.querySelectorAll('.revele');
  if (moins || !('IntersectionObserver' in window)) {
    elements.forEach((el) => el.classList.add('vu'));
  } else {
    const obs = new IntersectionObserver((entrees) => {
      entrees.forEach((e) => { if (e.isIntersecting) { e.target.classList.add('vu'); obs.unobserve(e.target); } });
    }, { rootMargin: '0px 0px -12% 0px', threshold: 0.15 });
    elements.forEach((el) => obs.observe(el));
  }

  page.querySelectorAll('[data-comparer]').forEach((bloc) => {
    const curseur = bloc.querySelector('[data-comparer-curseur]');
    const maj = () => bloc.style.setProperty('--pos', `${curseur.value}%`);
    curseur.addEventListener('input', maj);
    maj();
  });

  // Après un envoi, le message (merci ou erreur) reçoit le focus : il est lu par le lecteur d'écran.
  const message = page.querySelector('[data-vitrine-message]');
  if (message) { message.scrollIntoView({ block: 'center' }); message.focus({ preventScroll: true }); }
}
