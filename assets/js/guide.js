// LOT 9.3 c : guide d'installation. Déjà installée (ouverte en plein écran) : on le dit.
// Android / Chrome qui propose l'installation : bouton « Installer maintenant ». Sinon, les étapes suffisent.
const guide = document.querySelector('[data-guide-installer]');
if (guide) {
  const installee = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
  if (installee) guide.querySelector('[data-guide-deja]').hidden = false;
  let invite = null;
  const bloc = guide.querySelector('[data-guide-bouton]');
  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); invite = e; if (!installee) bloc.hidden = false; });
  guide.querySelector('[data-installer]').addEventListener('click', () => {
    if (!invite) return;
    invite.prompt();
    invite.userChoice.finally(() => { invite = null; bloc.hidden = true; });
  });
  window.addEventListener('appinstalled', () => { bloc.hidden = true; guide.querySelector('[data-guide-deja]').hidden = false; });
}
