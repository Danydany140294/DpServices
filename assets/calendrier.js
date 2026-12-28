/*
 * LOT 4 : calendrier des trois rôles. Sans JavaScript, tout marche (liens et formulaires) ;
 * ce fichier ajoute seulement :
 *  - la fenêtre d'une mission sans recharger la page (fenêtre native <dialog> : le clavier reste
 *    dedans, Échap ferme), fermeture par le bouton, Échap ou un clic à côté ;
 *  - sur téléphone, le panneau du bas qui suit le doigt et se ferme en le tirant vers le bas ;
 *  - en mode « Déplacer » (admin), le choix d'un créneau d'un toucher ou d'un clic.
 * Le serveur revérifie tout (droits, statut, conflits).
 */
import './styles/ecrans/calendrier-lot4.css';

const reduit = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

function initFenetre(cal) {
    const dialog = cal.querySelector('#cal-fenetre');
    if (!dialog || typeof dialog.showModal !== 'function') return;
    let declencheur = null;
    let chargement = null;

    const fermer = () => { if (dialog.open) dialog.close(); };
    dialog.addEventListener('close', () => {
        dialog.style.transform = '';
        if (declencheur && document.contains(declencheur)) declencheur.focus();
        declencheur = null;
    });
    dialog.addEventListener('click', (e) => {
        if (e.target === dialog) { fermer(); return; } // clic à côté (sur le fond)
        if (e.target.closest('[data-fen-fermer]')) fermer();
    });

    const montrer = () => {
        if (!dialog.open) dialog.showModal();
        (dialog.querySelector('.fen__actions .btn') || dialog.querySelector('[data-fen-fermer]'))?.focus();
    };

    // Ouverte par le serveur (lien sans JavaScript, ou retour sur la page) : on la rend modale.
    if (dialog.hasAttribute('data-ouvrir') && dialog.innerHTML.trim() !== '') {
        dialog.removeAttribute('data-ouvrir');
        montrer();
    }

    const modele = cal.dataset.fragment || '';
    cal.addEventListener('click', async (e) => {
        const lien = e.target.closest('a.cal-ev[data-mission]');
        if (!lien || cal.classList.contains('cal--deplacer') || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        declencheur = lien;
        const id = lien.dataset.mission;
        const url = new URL(modele.replace(/\/0(\/|$|\?)/, `/${id}$1`), window.location.href);
        url.search = new URL(lien.href, window.location.href).search;
        chargement?.abort();
        chargement = new AbortController();
        try {
            const r = await fetch(url, { headers: { Accept: 'text/html', 'X-Requested-With': 'fetch' }, credentials: 'same-origin', signal: chargement.signal });
            if (!r.ok) throw new Error(String(r.status));
            dialog.innerHTML = await r.text();
            montrer();
            marquerVue(cal, id);
        } catch (err) {
            if (err.name !== 'AbortError') window.location.href = lien.href; // repli : la page avec la fenêtre
        }
    });

    initGlisserPanneau(dialog, fermer);
}

/** Agent : la mission est marquée « consultée » (arrête la relance), comme avant. */
function marquerVue(cal, id) {
    const jeton = cal.dataset.ouvert;
    const modele = cal.dataset.ouvertUrl;
    if (!jeton || !modele) return;
    fetch(modele.replace(/\/0\//, `/${id}/`), { method: 'POST', headers: { 'X-CSRF-Token': jeton }, credentials: 'same-origin' }).catch(() => {});
}

/**
 * Panneau du bas (téléphone) : il suit le doigt sans retard quand on le tire vers le bas par sa
 * poignée ou son en-tête ; au-delà de 90 px, il se ferme ; sinon il revient souplement.
 */
function initGlisserPanneau(dialog, fermer) {
    let depart = null;
    let dy = 0;
    let image = 0;
    const telephone = () => window.matchMedia('(max-width: 767px)').matches;
    dialog.addEventListener('pointerdown', (e) => {
        if (!telephone() || !e.target.closest('.fen__tete') || e.target.closest('button, a')) return;
        depart = e.clientY;
        dy = 0;
        dialog.classList.add('tire');
        dialog.setPointerCapture?.(e.pointerId);
    });
    dialog.addEventListener('pointermove', (e) => {
        if (depart === null) return;
        dy = Math.max(0, e.clientY - depart);
        cancelAnimationFrame(image);
        image = requestAnimationFrame(() => { dialog.style.transform = `translate3d(0, ${dy}px, 0)`; });
    });
    const lacher = () => {
        if (depart === null) return;
        depart = null;
        dialog.classList.remove('tire');
        cancelAnimationFrame(image);
        if (dy > 90) { fermer(); return; }
        dialog.style.transform = '';
    };
    dialog.addEventListener('pointerup', lacher);
    dialog.addEventListener('pointercancel', lacher);
}

/** Mode « Déplacer » : un créneau touché remplit le jour et l'heure (rien n'est envoyé avant « Vérifier »). */
function initDeplacer(cal) {
    const form = cal.querySelector('[data-cal-deplacer]');
    if (!form) return;
    const date = form.querySelector('[data-dep-date]');
    const heure = form.querySelector('[data-dep-heure]');
    cal.addEventListener('click', (e) => {
        const c = e.target.closest('[data-creneau-date]');
        if (!c) return;
        date.value = c.dataset.creneauDate;
        heure.value = c.dataset.creneauHeure;
        cal.querySelectorAll('.cal-creneau[aria-pressed="true"]').forEach((b) => b.setAttribute('aria-pressed', 'false'));
        c.setAttribute('aria-pressed', 'true');
        form.querySelector('button[type="submit"]')?.focus({ preventScroll: true });
        form.scrollIntoView({ block: 'nearest', behavior: reduit() ? 'auto' : 'smooth' });
    });
}

/** La grille de la semaine s'ouvre sur l'heure utile (maintenant, ou la première mission). */
function initGrille(cal) {
    const cadre = cal.querySelector('.cal-grille-cadre');
    if (!cadre) return;
    const cible = cal.querySelector('.cal-ligne-or') || cal.querySelector('.cal-grille__col .cal-ev');
    if (cible && cadre.scrollHeight > cadre.clientHeight) {
        cadre.scrollTop = Math.max(0, cible.offsetTop - 80);
    }
    const auj = cal.querySelector('.cal-grille__jour[aria-current="date"]');
    if (auj && cadre.scrollWidth > cadre.clientWidth) {
        cadre.scrollLeft = Math.max(0, auj.offsetLeft - 64);
    }
}

/** Une étiquette ou une ligne qui sort de la case (bord intérieur), donc coupée. */
function deborde(ev) {
    const r = ev.getBoundingClientRect();
    const g = r.left + ev.clientLeft; const d = g + ev.clientWidth;
    const b = r.top + ev.clientTop + ev.clientHeight;
    return [...ev.querySelectorAll('.statut, .cal-ev__autre')].some((x) => {
        if (getComputedStyle(x).display === 'none') return false;
        const s = x.getBoundingClientRect();
        return s.right > d + 0.5 || s.left < g - 0.5 || s.bottom > b + 0.5;
    });
}

/** Grille : le mot de l'étiquette s'affiche s'il tient, sinon icône seule ; puis le nom se serre si la case est trop basse. */
function ajusterEtiquettes(cal) {
    cal.querySelectorAll('.cal-ev--grille').forEach((ev) => {
        if (ev.matches(':hover, :focus-visible')) return;
        delete ev.dataset.serre;
        ev.classList.add('cal-ev--mots');
        if (!deborde(ev)) return;
        ev.classList.remove('cal-ev--mots');
        for (let n = 1; n <= 5 && deborde(ev); n++) ev.dataset.serre = String(n);
    });
}

document.querySelectorAll('[data-cal]').forEach((cal) => {
    initFenetre(cal);
    initDeplacer(cal);
    initGrille(cal);
    ajusterEtiquettes(cal);
    let attente = 0;
    const relancer = () => { cancelAnimationFrame(attente); attente = requestAnimationFrame(() => ajusterEtiquettes(cal)); };
    window.addEventListener('resize', relancer);
    if (document.fonts) document.fonts.ready.then(relancer);
});
