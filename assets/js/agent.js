// LOT 3 — Espace agent : comportements des écrans (aucune ressource extérieure).
//
// File d'envoi (coches et photos) — règles :
// - un élément quitte le téléphone SEULEMENT quand le serveur répond en JSON { ok: true } et
//   confirme l'élément reçu (même identifiant de photo, même tâche et même état de coche) ;
// - redirection, page HTML, réponse illisible, 401, 403 de session, 408, 419, 429 et 5xx : on garde
//   tout et on réessaie plus tard ;
// - le jeton CSRF n'est jamais gardé dans la file : un jeton récent est demandé au moment de l'envoi ;
// - session expirée : la file reste ; seule une déconnexion volontaire (après avertissement) efface
//   les envois de l'agent ; les envois d'un autre agent ne sont ni montrés ni envoyés ;
// - refus définitif : la photo reste visible avec la raison, jusqu'à ce que l'agent la supprime ;
// - aucun code d'accès n'est gardé ;
// - commentaire sur une tâche (partie 1 b) : même règle que la coche, l'état envoyé est le texte entier
//   (vide = effacé), si bien qu'un renvoi ne double rien et qu'un texte modifié pendant l'envoi repart.

const BASE = 'dp-agent';
const ENTETES = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
const MAGASIN = 'file';

const corps = () => document.body.dataset;
const moi = () => corps().agent || '';

// ---------------------------------------------------------------- petite base locale (IndexedDB)
// Repli en mémoire si le téléphone refuse de garder (mémoire pleine, navigation privée) : l'agent
// est prévenu tout de suite que ces éléments seront perdus si la page se ferme.
const memoire = new Map();
let stockage = 'inconnu'; // 'ok' | 'indisponible'

function ouvrir() {
    return new Promise((resolve, reject) => {
        if (!('indexedDB' in window)) { reject(new Error('indexedDB absent')); return; }
        const req = indexedDB.open(BASE, 1);
        req.onupgradeneeded = () => req.result.createObjectStore(MAGASIN, { keyPath: 'cle' });
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
        req.onblocked = () => reject(new Error('base bloquée'));
    });
}
async function operation(mode, fn) {
    const db = await ouvrir();
    return new Promise((resolve, reject) => {
        let res;
        let tx;
        try {
            tx = db.transaction(MAGASIN, mode);
            res = fn(tx.objectStore(MAGASIN));
        } catch (e) { db.close(); reject(e); return; }
        tx.oncomplete = () => { db.close(); resolve(res && 'result' in res ? res.result : undefined); };
        tx.onerror = () => { db.close(); reject(tx.error); };
        tx.onabort = () => { db.close(); reject(tx.error || new Error('abandon')); };
    });
}
async function mettre(item) {
    if (stockage !== 'indisponible') {
        try {
            await operation('readwrite', (s) => s.put(item));
            memoire.delete(item.cle);
            return true;
        } catch (e) {
            stockage = 'indisponible';
        }
    }
    memoire.set(item.cle, item);
    alerteStockage(true);
    return false;
}
async function retirer(cle) {
    memoire.delete(cle);
    try { await operation('readwrite', (s) => s.delete(cle)); } catch (e) { /* rien à retirer */ }
}
async function tout() {
    let items = [];
    try { items = (await operation('readonly', (s) => s.getAll())) || []; } catch (e) { items = []; }
    const cles = new Set(items.map((i) => i.cle));
    return items.concat(Array.from(memoire.values()).filter((i) => !cles.has(i.cle)));
}
// Mes éléments seulement (jamais ceux d'un autre agent sur le même téléphone).
const miens = async () => (await tout()).filter((i) => moi() !== '' && String(i.utilisateur) === String(moi()));
const autres = async () => (await tout()).filter((i) => moi() !== '' && String(i.utilisateur) !== String(moi()));
const aEnvoyer = (items) => items.filter((i) => !i.refus);
const supprimerBase = () => new Promise((resolve) => {
    if (!('indexedDB' in window)) { resolve(); return; }
    const req = indexedDB.deleteDatabase(BASE);
    req.onsuccess = req.onerror = req.onblocked = () => resolve();
});

async function verifierStockage() {
    try {
        const db = await ouvrir();
        db.close();
        stockage = 'ok';
        if (navigator.storage?.persist) navigator.storage.persist().catch(() => {});
        if (navigator.storage?.estimate) {
            const { quota, usage } = await navigator.storage.estimate();
            if (quota && quota - usage < 15 * 1024 * 1024) alerteStockage(false);
        }
    } catch (e) {
        stockage = 'indisponible';
        alerteStockage(true);
    }
}
function alerteStockage(indisponible) {
    let z = document.querySelector('[data-alerte-stockage]');
    if (!z) {
        z = document.createElement('p');
        z.className = 'alerte-stockage';
        z.setAttribute('data-alerte-stockage', '');
        z.setAttribute('role', 'alert');
        (document.querySelector('#contenu') || document.body).prepend(z);
    }
    z.textContent = indisponible
        ? 'Ce téléphone ne peut pas garder les photos en attente (mémoire pleine ou navigation privée). Restez sur cette page avec du réseau jusqu’à la fin des envois : si la page se ferme, ils seront perdus.'
        : 'La mémoire de ce téléphone est presque pleine : libérez de la place pour que les photos puissent attendre le réseau.';
}

// ---------------------------------------------------------------- état affiché
const etat = { connexion: false, probleme: null };

function bandeau() {
    let b = document.querySelector('[data-bandeau-reseau]');
    if (!b) {
        b = document.createElement('div');
        b.className = 'bandeau-reseau';
        b.setAttribute('data-bandeau-reseau', '');
        b.setAttribute('role', 'status');
        b.innerHTML = '<span data-bandeau-texte></span><a class="bandeau-reseau__action" data-bandeau-lien hidden></a><button type="button" class="bandeau-reseau__action" data-bandeau-bouton hidden>Réessayer</button>';
        b.querySelector('[data-bandeau-bouton]').addEventListener('click', () => { etat.probleme = null; envoyer(); });
        // Écran Terminer : le bandeau passe en haut pour ne pas cacher la glissière ni le bouton.
        if (document.querySelector('[data-terminer]')) b.classList.add('bandeau-reseau--haut');
        document.body.append(b);
    }
    return b;
}
const pluriel = (n, mot) => `${n} ${mot}${n > 1 ? 's' : ''}`;
function decrire(items) {
    const p = items.filter((i) => i.type === 'photo').length;
    const c = items.filter((i) => i.type === 'coche').length;
    const s = items.filter((i) => i.type === 'suppression').length;
    const m = items.filter((i) => i.type === 'commentaire').length;
    return [p ? pluriel(p, 'photo') : '', c ? pluriel(c, 'coche') : '', m ? pluriel(m, 'commentaire') : '', s ? pluriel(s, 'suppression') : ''].filter(Boolean).join(' et ');
}

async function majEtat() {
    const items = await miens();
    const attente = aEnvoyer(items);
    const refusees = items.filter((i) => i.refus);
    const hors = !navigator.onLine;
    const b = bandeau();
    const texte = b.querySelector('[data-bandeau-texte]');
    const lien = b.querySelector('[data-bandeau-lien]');
    const bouton = b.querySelector('[data-bandeau-bouton]');
    lien.hidden = true;
    bouton.hidden = true;
    b.classList.toggle('bandeau-reseau--alerte', etat.connexion);
    b.setAttribute('role', etat.connexion ? 'alert' : 'status');
    if (etat.connexion) {
        b.hidden = false;
        texte.textContent = attente.length
            ? `Reconnectez-vous, vos photos sont gardées sur ce téléphone (${decrire(attente)} en attente).`
            : 'Reconnectez-vous, vos photos sont gardées sur ce téléphone.';
        lien.textContent = 'Me reconnecter';
        lien.href = corps().connexionUrl || '/login';
        lien.hidden = false;
    } else if (attente.length && hors) {
        b.hidden = false;
        texte.textContent = `Pas de réseau. En attente sur ce téléphone : ${decrire(attente)}. Envoi automatique au retour du réseau.`;
    } else if (attente.length && etat.probleme) {
        b.hidden = false;
        texte.textContent = `Le serveur ne répond pas pour l’instant. En attente sur ce téléphone : ${decrire(attente)}. Nouvel essai automatique.`;
        bouton.hidden = false;
    } else if (attente.length) {
        b.hidden = false;
        texte.textContent = `Envoi en cours : ${decrire(attente)}…`;
    } else if (hors) {
        b.hidden = false;
        texte.textContent = 'Pas de réseau. Vos coches et photos resteront sur le téléphone et partiront seules au retour du réseau.';
    } else if (refusees.length && !document.querySelector('[data-photos]')) {
        b.hidden = false;
        texte.textContent = `Photos refusées sur ce téléphone : ${refusees.length}. Voyez la raison, puis supprimez-les.`;
        lien.textContent = 'Voir';
        lien.href = (corps().photosUrl || '').replace('/0/', `/${refusees[0].mission}/`);
        lien.hidden = false;
    } else {
        b.hidden = true;
    }
    document.querySelectorAll('[data-attente]').forEach((zone) => {
        const mission = zone.closest('[data-mission]')?.dataset.mission;
        const lesMiens = attente.filter((i) => String(i.mission) === String(mission));
        zone.hidden = lesMiens.length === 0;
        const t = zone.querySelector('[data-attente-texte]');
        if (t) t.textContent = lesMiens.length === 0 ? '' : `En attente d’envoi : ${decrire(lesMiens)}${hors ? ' (pas de réseau)' : ''}.`;
    });
    // « Terminer » : envoyer la fin avec des envois en attente demande une confirmation claire.
    document.querySelectorAll('[data-form-fin]').forEach((form) => {
        const mission = form.closest('[data-mission]')?.dataset.mission;
        const lesMiens = attente.filter((i) => String(i.mission) === String(mission));
        if (lesMiens.length > 0) {
            form.dataset.confirm = `En attente d’envoi : ${decrire(lesMiens)}. Si vous envoyez la fin maintenant, ces éléments seront perdus : la mission sera fermée avant leur arrivée. Vous pouvez aussi attendre qu’ils partent.`;
            form.dataset.confirmTitle = 'Envois en attente';
            form.dataset.confirmOk = 'Envoyer la fin quand même';
            form.dataset.confirmBack = 'Attendre les envois';
            form.setAttribute('data-confirm-danger', '');
        } else {
            delete form.dataset.confirm;
            delete form.dataset.confirmBack;
            form.removeAttribute('data-confirm-danger');
        }
    });
    // Envoi en pause : les photos « Envoi… » repassent « En attente ».
    if (!envoiEnCours) {
        document.querySelectorAll('[data-photo].ph--envoi').forEach((f) => {
            f.className = 'ph ph--attente';
            const e = f.querySelector('.ph__etat');
            if (e) e.textContent = 'En attente';
        });
    }
    await majAutres();
    return items;
}

// Envois d'un autre agent sur ce téléphone : jamais montrés ni envoyés ; effacés seulement après
// avertissement.
async function majAutres() {
    const n = (await autres()).length;
    let z = document.querySelector('[data-autres]');
    if (n === 0) { if (z) z.remove(); return; }
    if (!z) {
        z = document.createElement('form');
        z.className = 'alerte-autres';
        z.setAttribute('data-autres', '');
        z.innerHTML = '<span data-autres-texte></span><button type="submit" class="btn btn--secondaire btn--petit">Les effacer</button>';
        z.dataset.confirmTitle = 'Effacer ces envois ?';
        z.dataset.confirmOk = 'Effacer';
        z.setAttribute('data-confirm-danger', '');
        z.addEventListener('submit', async (e) => {
            e.preventDefault();
            if (z.dataset.confirmed !== '1') return;
            delete z.dataset.confirmed;
            for (const i of await autres()) await retirer(i.cle);
            majEtat();
        });
        (document.querySelector('#contenu') || document.body).prepend(z);
    }
    z.dataset.confirm = n === 1
        ? 'Cet envoi appartient à une autre personne qui ne s’est pas encore reconnectée sur ce téléphone. Une fois effacé, il sera perdu.'
        : `Ces ${n} envois appartiennent à une autre personne qui ne s’est pas encore reconnectée sur ce téléphone. Une fois effacés, ils seront perdus.`;
    z.querySelector('[data-autres-texte]').textContent = `Ce téléphone garde ${pluriel(n, 'envoi')} d’une autre personne. Rien n’est envoyé avec votre compte : tout partira quand elle se reconnectera.`;
}

// ---------------------------------------------------------------- envoi de la file
function estJson(rep) {
    return (rep.headers.get('content-type') || '').includes('application/json');
}
async function lireJson(rep) {
    if (!estJson(rep)) return null;
    try { return await rep.json(); } catch (e) { return null; }
}
async function demanderJeton(mission) {
    const url = (corps().jetonUrl || '').replace('/0/', `/${mission}/`);
    let rep;
    try {
        rep = await fetch(url, { credentials: 'same-origin', redirect: 'manual', cache: 'no-store', headers: ENTETES });
    } catch (e) { return { pause: 'reseau' }; }
    if (rep.type === 'opaqueredirect' || rep.status === 401) return { login: true };
    const json = await lireJson(rep);
    if (rep.ok && json && json.ok === true && json.token) return { token: json.token };
    if (json && json.final === true && rep.status === 403) return { refus: json.message || 'Mission refusée.' };
    return { pause: 'serveur' };
}
function confirme(item, json) {
    if (item.type === 'photo') return json.client_id === item.cle;
    if (item.type === 'suppression') return String(json.deleted) === String(item.photo);
    if (item.type === 'commentaire') return String(json.task) === String(item.tache) && json.comment === item.texte;
    return String(json.task) === String(item.tache) && json.done === item.done;
}
async function envoyerUn(item, jeton) {
    const donnees = new FormData();
    donnees.append('_token', jeton);
    if (item.type === 'coche') {
        donnees.append('done', item.done ? '1' : '0');
    } else if (item.type === 'commentaire') {
        donnees.append('comment', item.texte);
    } else if (item.type === 'suppression') {
        // rien d'autre que le jeton
    } else {
        donnees.append('client_id', item.cle);
        donnees.append('room', item.room || '');
        donnees.append('photo', item.blob, 'photo.jpg');
    }
    let rep;
    try {
        rep = await fetch(item.url, { method: 'POST', body: donnees, credentials: 'same-origin', redirect: 'manual', headers: ENTETES });
    } catch (e) {
        return { etat: 'pause', raison: 'reseau' };
    }
    if (rep.type === 'opaqueredirect' || rep.redirected || rep.status === 401) return { etat: 'login' };
    const json = await lireJson(rep);
    if (rep.ok) {
        return json && json.ok === true && confirme(item, json) ? { etat: 'ok', json } : { etat: 'pause', raison: 'illisible' };
    }
    if (rep.status === 403 && json && json.csrf === true) return { etat: 'csrf' };
    if ([408, 419, 429].includes(rep.status) || rep.status >= 500) return { etat: 'pause', raison: 'serveur' };
    if (rep.status === 413) return { etat: 'refus', message: 'Photo trop lourde (12 Mo au plus).' };
    if (json && json.final === true && [403, 404, 415, 422].includes(rep.status)) return { etat: 'refus', message: json.message || 'Refusé.' };
    return { etat: 'pause', raison: 'illisible' };
}
// Version d'un élément : change à chaque nouvel état (coche recochée, photo remise en file).
const nouvelleVersion = () => `${Date.now()}-${Math.random().toString(36).slice(2)}`;

// Dans UNE seule opération sur la base du téléphone : agit seulement si l'élément n'a pas changé
// depuis le début de son envoi. Réponses : 'fait', 'change' (nouvel état arrivé entre-temps),
// 'absent' (supprimé entre-temps par l'agent), 'erreur' (base illisible : on réessaiera).
async function siInchange(item, action, message = '') {
    const m = memoire.get(item.cle);
    if (m) {
        if (m.version !== item.version) return 'change';
        if (action === 'retirer') memoire.delete(item.cle); else memoire.set(item.cle, { ...m, refus: message });
        return 'fait';
    }
    if (stockage === 'indisponible') return 'absent';
    let db;
    try { db = await ouvrir(); } catch (e) { return 'erreur'; }
    return new Promise((resolve) => {
        let res = 'absent';
        let tx;
        try {
            tx = db.transaction(MAGASIN, 'readwrite');
            const s = tx.objectStore(MAGASIN);
            const g = s.get(item.cle);
            g.onsuccess = () => {
                const cur = g.result;
                if (!cur) { res = 'absent'; return; }
                if (cur.version !== item.version) { res = 'change'; return; }
                if (action === 'retirer') s.delete(item.cle); else s.put({ ...cur, refus: message });
                res = 'fait';
            };
        } catch (e) { db.close(); resolve('erreur'); return; }
        tx.oncomplete = () => { db.close(); resolve(res); };
        tx.onerror = () => { db.close(); resolve('erreur'); };
        tx.onabort = () => { db.close(); resolve('erreur'); };
    });
}

// Photo supprimée par l'agent pendant son envoi, mais arrivée sur le serveur : on l'efface aussi
// du serveur (élément « suppression » dans la file, rejoué jusqu'à confirmation).
async function supprimerAussiSurServeur(item, json) {
    if (!json.delete_url) return;
    await mettre({ cle: `suppr-${item.cle}`, type: 'suppression', mission: item.mission, url: json.delete_url, photo: json.id, utilisateur: moi(), version: nouvelleVersion(), cree: Date.now() });
}

async function refuser(item, message) {
    if (item.type === 'photo') {
        const r = await siInchange(item, 'refuser', message);
        if (r === 'fait') photoRefusee(item.cle, message);
        return r;
    }
    // Coche refusée (mission fermée, tâche supprimée) ou suppression refusée : plus d'effet possible.
    const r = await siInchange(item, 'retirer');
    if (r === 'fait') {
        erreur(item.type === 'suppression'
            ? `La photo supprimée était déjà arrivée et n’a pas pu être retirée : ${message} Prévenez l’équipe.`
            : message);
    }
    return r;
}

let envoiEnCours = false;
let relancer = false;
async function tourDEnvoi() {
    const jetons = new Map();
    // Plusieurs passes : un élément changé pendant son envoi repart tout de suite avec son nouvel état.
    for (let passe = 0; passe < 6; passe++) {
        let aRefaire = false;
        for (const item of aEnvoyer(await miens())) {
            if (!navigator.onLine) { etat.probleme = 'reseau'; return; }
            let jeton = jetons.get(item.mission);
            if (!jeton) {
                const r = await demanderJeton(item.mission);
                if (r.login) { etat.connexion = true; return; }
                if (r.pause) { etat.probleme = r.pause; return; }
                if (r.refus) { if (await refuser(item, r.refus) === 'change') aRefaire = true; continue; }
                jeton = r.token;
                jetons.set(item.mission, jeton);
            }
            let res = await envoyerUn(item, jeton);
            if (res.etat === 'csrf') {
                // Jeton périmé : un seul nouvel essai avec un jeton tout neuf.
                const r = await demanderJeton(item.mission);
                if (r.login) { etat.connexion = true; return; }
                if (!r.token) { etat.probleme = 'serveur'; return; }
                jetons.set(item.mission, r.token);
                res = await envoyerUn(item, r.token);
                if (res.etat === 'csrf') res = { etat: 'pause', raison: 'serveur' };
            }
            if (res.etat === 'ok') {
                const r = await siInchange(item, 'retirer');
                if (r === 'change') { aRefaire = true; continue; }
                if (r === 'erreur') { etat.probleme = 'serveur'; return; }
                if (item.type === 'photo') {
                    if (r === 'absent') { await supprimerAussiSurServeur(item, res.json); aRefaire = true; continue; }
                    photoEnvoyee(item.cle, res.json);
                }
            } else if (res.etat === 'login') {
                etat.connexion = true;
                return;
            } else if (res.etat === 'refus') {
                if (await refuser(item, res.message) === 'change') aRefaire = true;
            } else {
                etat.probleme = res.raison;
                return;
            }
        }
        if (!aRefaire) break;
    }
    etat.probleme = null;
}
async function envoyer() {
    if (moi() === '') { await majEtat(); return; }
    // Un envoi tourne déjà : on en relancera un juste après (pour le nouvel état d'une coche, par exemple).
    if (envoiEnCours) { relancer = true; await majEtat(); return; }
    envoiEnCours = true;
    relancer = false;
    try {
        if (navigator.onLine) {
            etat.connexion = false;
            // Un seul envoi à la fois, même avec deux onglets ouverts (le serveur évite aussi les doublons).
            if (navigator.locks?.request) {
                await navigator.locks.request('dp-agent-envoi', { ifAvailable: true }, async (verrou) => { if (verrou) await tourDEnvoi(); });
            } else {
                await tourDEnvoi();
            }
        }
    } finally {
        envoiEnCours = false;
        await majEtat();
        if (relancer && navigator.onLine) { relancer = false; envoyer(); }
    }
}
function erreur(message) {
    const z = document.querySelector('[data-erreur]');
    if (z) { z.textContent = message; z.hidden = false; }
}

// ---------------------------------------------------------------- checklist
function vibrer(ms) {
    if (navigator.vibrate && (!navigator.userActivation || navigator.userActivation.hasBeenActive)) {
        try { navigator.vibrate(ms); } catch (e) { /* non pris en charge */ }
    }
}
function initChecklist(racine) {
    const mission = racine.dataset.mission;
    const majCompte = () => {
        const toutes = racine.querySelectorAll('[data-tache]');
        const faites = racine.querySelectorAll('[data-tache].ok').length;
        const pct = toutes.length ? Math.round((faites / toutes.length) * 100) : 0;
        const anneau = racine.querySelector('[data-anneau]');
        if (anneau) {
            anneau.style.setProperty('--p', pct);
            anneau.setAttribute('aria-label', `${faites} tâches faites sur ${toutes.length}`);
        }
        const c = racine.querySelector('[data-compte]');
        if (c) c.textContent = `${faites}/${toutes.length}`;
        racine.querySelectorAll('section').forEach((s) => {
            const n = s.querySelector('[data-piece-compte]');
            if (n) n.textContent = `${s.querySelectorAll('[data-tache].ok').length}/${s.querySelectorAll('[data-tache]').length}`;
        });
    };
    initCommentaires(racine, mission);
    racine.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-tache]');
        if (!b || b.disabled) return;
        const done = !b.classList.contains('ok');
        b.classList.toggle('ok', done);
        b.setAttribute('aria-pressed', done ? 'true' : 'false');
        majCompte();
        vibrer(done ? 15 : 8);
        await mettre({ cle: `coche-${b.dataset.tache}`, type: 'coche', mission, tache: b.dataset.tache, url: b.dataset.url, done, utilisateur: moi(), version: nouvelleVersion(), cree: Date.now() });
        envoyer();
    });
    // Coches encore en attente (page rechargée hors ligne) : on affiche l'état local.
    miens().then((items) => {
        aEnvoyer(items).filter((i) => i.type === 'coche' && String(i.mission) === String(mission)).forEach((i) => {
            const b = racine.querySelector(`[data-tache="${i.tache}"]`);
            if (b) { b.classList.toggle('ok', i.done); b.setAttribute('aria-pressed', i.done ? 'true' : 'false'); }
        });
        majCompte();
    });
}

// ---------------------------------------------------------------- commentaires sur une tâche (partie 1 b)
// Même texte que le serveur garde : espaces regroupés, bords retirés, 300 caractères au plus.
const normaliser = (t) => Array.from(String(t || '').replace(/\s+/g, ' ').trim()).slice(0, 300).join('');
function signeCommentaire(racine, tache, texte) {
    const b = racine.querySelector(`[data-comm-ouvrir="${tache}"]`);
    if (!b) return;
    b.classList.toggle('a-comm', texte !== '');
    b.setAttribute('aria-label', `${b.dataset.libelle}${texte !== '' ? ' (un commentaire existe)' : ''}`);
}
// LOT 12, partie 1 (iPhone) : la tâche touchée reste à sa place.
// Zone réellement visible = sous le bandeau du haut, au-dessus de la barre du bas et du clavier
// (visualViewport : sur iPhone, le clavier ne réduit pas la page, seulement la partie visible).
function zoneVisible() {
    const vv = window.visualViewport;
    const haut = Math.max(document.querySelector('.entete')?.getBoundingClientRect().bottom ?? 0, vv ? vv.offsetTop : 0) + 8;
    let bas = vv ? vv.offsetTop + vv.height : window.innerHeight;
    const nav = document.querySelector('.nav-bas');
    if (nav && getComputedStyle(nav).display !== 'none' && getComputedStyle(nav).visibility !== 'hidden') bas = Math.min(bas, nav.getBoundingClientRect().top);
    return { haut, bas: bas - 8 };
}
// Défilement immédiat (jamais animé : rien ne bouge sous le doigt).
const defiler = (dy) => { if (Math.abs(dy) >= 1) window.scrollBy({ top: dy, left: 0, behavior: 'instant' }); };
// Ouverture : la tâche juste sous le bandeau si tout tient, sinon la zone de texte et ses boutons juste au-dessus du clavier.
function placerOuvert(ligne, z) {
    const { haut, bas } = zoneVisible();
    const l = ligne.getBoundingClientRect();
    const fin = (z.querySelector('.comm__actions') || z).getBoundingClientRect().bottom;
    if (l.top >= haut && fin <= bas) return;
    defiler(fin - l.top <= bas - haut ? l.top - haut : fin - bas);
}
// Champ qui grandit avec le texte (6 lignes au plus, puis il défile) : un long commentaire reste lisible.
function ajusterChamp(t) {
    t.style.height = 'auto';
    t.style.height = `${Math.min(t.scrollHeight + 2, 6 * 22 + 24)}px`;
}
// Place gardée pendant un aller-retour vers « Problème » ou « Photos » (onglet en cours seulement).
const CLE_PLACE = 'dp-checklist-place';
// y : hauteur de la tâche à l'écran à garder (celle d'avant l'ouverture du commentaire, si elle est connue).
function garderPlace(mission, id, y = null) {
    const t = id ? document.querySelector(`[data-tache="${id}"]`) : null;
    const haut = y !== null ? y : (t ? t.getBoundingClientRect().top : null);
    try { sessionStorage.setItem(CLE_PLACE, JSON.stringify({ mission: String(mission), id: id || null, y: haut === null ? null : Math.round(haut), sy: Math.round(window.scrollY), quand: Date.now() })); } catch (e) { /* rien */ }
    // Au retour, c'est nous qui replaçons la page (le navigateur reprendrait sa propre position).
    try { window.history.scrollRestoration = 'manual'; } catch (e) { /* rien */ }
}
function reprendrePlace(mission) {
    let p = null;
    try { p = JSON.parse(sessionStorage.getItem(CLE_PLACE) || 'null'); sessionStorage.removeItem(CLE_PLACE); } catch (e) { return false; }
    if (!p || p.mission !== String(mission) || Date.now() - p.quand > 30 * 60 * 1000) return false;
    const remettre = () => {
        const t = p.id ? document.querySelector(`[data-tache="${p.id}"]`) : null;
        if (t && p.y !== null) defiler(t.getBoundingClientRect().top - p.y);
        else window.scrollTo({ top: p.sy, left: 0, behavior: 'instant' });
    };
    try { window.history.scrollRestoration = 'auto'; } catch (e) { /* rien */ }
    remettre();
    // Polices, images et lignes d'état arrivées après coup : on recale encore quelques fois.
    requestAnimationFrame(remettre);
    document.fonts?.ready?.then(remettre);
    window.addEventListener('load', remettre, { once: true });
    setTimeout(remettre, 350);
    return true;
}
function initCommentaires(racine, mission) {
    const zone = (id) => racine.querySelector(`[data-comm="${id}"]`);
    let ouverte = null; // { id, y } : position de la tâche à l'écran avant l'ouverture
    let derniere = null; // dernière tâche touchée (coche ou commentaire)
    const ligneDe = (id) => racine.querySelector(`[data-tache="${id}"]`)?.closest('.tache-ligne');
    // Pendant la saisie, la barre du bas se retire : elle ne cache jamais le champ ni ses boutons.
    const saisie = (oui) => document.documentElement.classList.toggle('agent-saisie', oui);
    racine.addEventListener('focusin', (e) => { if (e.target.closest('[data-comm-texte]')) saisie(true); });
    racine.addEventListener('focusout', (e) => { if (e.target.closest('[data-comm-texte]')) setTimeout(() => saisie(!!document.activeElement?.closest?.('[data-comm-texte]')), 0); });
    // Clavier qui s'ouvre ou se ferme : la zone visible change, on recale (pendant une seconde).
    let suivi = 0;
    const suivre = (fn) => {
        const vv = window.visualViewport;
        if (!vv) return;
        const id = ++suivi;
        const h = () => { if (id === suivi) fn(); };
        vv.addEventListener('resize', h); vv.addEventListener('scroll', h);
        setTimeout(() => { vv.removeEventListener('resize', h); vv.removeEventListener('scroll', h); }, 1000);
    };
    const fermer = (id) => {
        const z = zone(id);
        const b = racine.querySelector(`[data-comm-ouvrir="${id}"]`);
        const y = ouverte && ouverte.id === id ? ouverte.y : null;
        ouverte = null;
        if (z) z.hidden = true;
        if (b) { b.setAttribute('aria-expanded', 'false'); b.focus({ preventScroll: true }); }
        saisie(false);
        // Retour exact : la tâche revient à la hauteur où elle était avant l'ouverture.
        const remettre = () => { const l = ligneDe(id); if (l && y !== null) defiler(l.getBoundingClientRect().top - y); };
        remettre();
        requestAnimationFrame(remettre);
        suivre(remettre);
    };
    const enregistrer = async (id, texteBrut) => {
        const z = zone(id);
        if (!z) return;
        const texte = normaliser(texteBrut);
        const champ = z.querySelector('[data-comm-texte]');
        champ.value = texte;
        signeCommentaire(racine, id, texte);
        await mettre({ cle: `comm-${id}`, type: 'commentaire', mission, tache: id, url: z.dataset.url, texte, utilisateur: moi(), version: nouvelleVersion(), cree: Date.now() });
        const etatZone = z.querySelector('[data-comm-etat]');
        if (etatZone) etatZone.textContent = texte === '' ? 'Commentaire effacé.' : (navigator.onLine ? 'Commentaire enregistré.' : 'Commentaire gardé sur ce téléphone, envoyé dès le retour du réseau.');
        envoyer();
    };
    racine.addEventListener('click', (e) => {
        const ouvrir = e.target.closest('[data-comm-ouvrir]');
        if (ouvrir) {
            e.preventDefault();
            if (ouvrir.disabled) return;
            const z = zone(ouvrir.dataset.commOuvrir);
            if (!z) return;
            const id = ouvrir.dataset.commOuvrir;
            derniere = id;
            if (!z.hidden) { fermer(id); return; }
            const ligne = ligneDe(id);
            ouverte = { id, y: ligne ? ligne.getBoundingClientRect().top : null };
            z.hidden = false;
            ouvrir.setAttribute('aria-expanded', 'true');
            const t = z.querySelector('[data-comm-texte]');
            ajusterChamp(t);
            // Focus sans défilement automatique du navigateur : c'est nous qui plaçons la tâche.
            t.focus({ preventScroll: true });
            t.setSelectionRange(t.value.length, t.value.length);
            t.scrollTop = t.scrollHeight;
            saisie(true);
            if (ligne) { placerOuvert(ligne, z); requestAnimationFrame(() => placerOuvert(ligne, z)); suivre(() => { if (!z.hidden) placerOuvert(ligne, z); }); }
            return;
        }
        const coche = e.target.closest('[data-tache]');
        if (coche) derniere = coche.dataset.tache;
        const z = e.target.closest('[data-comm]');
        if (!z) return;
        const id = z.dataset.comm;
        if (e.target.closest('[data-comm-enregistrer]')) { enregistrer(id, z.querySelector('[data-comm-texte]').value).then(() => fermer(id)); return; }
        if (e.target.closest('[data-comm-effacer]')) { enregistrer(id, '').then(() => fermer(id)); return; }
        if (e.target.closest('[data-comm-probleme]')) {
            garderPlace(mission, id, ouverte && ouverte.id === id ? ouverte.y : null);
            // Le texte part vers « Problème » sans passer par l'adresse de la page.
            try { sessionStorage.setItem('dp-probleme-texte', z.querySelector('[data-comm-texte]').value.trim()); } catch (err) { /* rien */ }
        }
    });
    // Clavier de l'iPhone : « OK » (Entrée) enregistre, Échap ferme sans rien changer.
    racine.addEventListener('keydown', (e) => {
        const t = e.target.closest('[data-comm-texte]');
        if (!t) return;
        const id = t.closest('[data-comm]').dataset.comm;
        if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); enregistrer(id, t.value).then(() => fermer(id)); }
        if (e.key === 'Escape') { e.preventDefault(); fermer(id); }
    });
    racine.addEventListener('input', (e) => {
        const t = e.target.closest('[data-comm-texte]');
        if (!t) return;
        const n = t.closest('[data-comm]').querySelector('[data-comm-compte]');
        if (n) n.textContent = `${Array.from(t.value).length}/300`;
        ajusterChamp(t);
        const ligne = t.closest('.tache-ligne');
        if (ligne) placerOuvert(ligne, t.closest('[data-comm]'));
    });
    // Retour arrière depuis « Problème » (page gardée en mémoire par Safari) : la barre du bas revient
    // si aucun champ n'a le focus ; la page est déjà à la même place.
    window.addEventListener('pageshow', (e) => {
        if (e.persisted) saisie(!!document.activeElement?.closest?.('[data-comm-texte]'));
    });
    // Départ vers « Photos de fin » (ou toute autre page de la mission) : la place est gardée.
    racine.addEventListener('click', (e) => {
        const a = e.target.closest('a[href]');
        if (a && !a.closest('[data-comm]')) garderPlace(mission, derniere);
    });
    // Commentaires encore en attente (page rechargée hors ligne) : on affiche le texte local.
    miens().then((items) => {
        aEnvoyer(items).filter((i) => i.type === 'commentaire' && String(i.mission) === String(mission)).forEach((i) => {
            const z = zone(i.tache);
            if (z) z.querySelector('[data-comm-texte]').value = i.texte;
            signeCommentaire(racine, i.tache, i.texte);
        });
    });
}
// Page « Problème » ouverte depuis un commentaire : le texte est repris une fois, si la description est vide.
function reprendreTexteProbleme() {
    let texte = '';
    try { texte = sessionStorage.getItem('dp-probleme-texte') || ''; sessionStorage.removeItem('dp-probleme-texte'); } catch (err) { return; }
    const champ = document.querySelector('textarea[name$="[description]"]');
    if (texte && champ && champ.value.trim() === '') champ.value = texte;
}

// ---------------------------------------------------------------- photos
function idPhoto() {
    const a = new Uint8Array(12);
    crypto.getRandomValues(a);
    return `ph-${Array.from(a, (x) => x.toString(16).padStart(2, '0')).join('')}`;
}
// Allège et redresse la photo dans le téléphone (1600 px, JPEG) : le JPEG recréé n'a plus aucune
// métadonnée (GPS, appareil). Le serveur refait le même travail de toute façon.
async function alleger(fichier) {
    try {
        const bmp = await createImageBitmap(fichier, { imageOrientation: 'from-image' });
        const r = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
        const c = document.createElement('canvas');
        c.width = Math.round(bmp.width * r);
        c.height = Math.round(bmp.height * r);
        const ctx = c.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, c.width, c.height);
        ctx.drawImage(bmp, 0, 0, c.width, c.height);
        bmp.close?.();
        const blob = await new Promise((res) => c.toBlob(res, 'image/jpeg', 0.82));
        return blob || fichier;
    } catch (e) {
        return fichier; // format que le navigateur ne sait pas lire : le serveur expliquera
    }
}
function figurePhoto(cle, urlImage, texte, classe) {
    const f = document.createElement('figure');
    f.className = `ph ${classe}`;
    f.dataset.photo = cle;
    f.innerHTML = '<span class="ph__voir"><img alt="Photo pas encore envoyée"></span><figcaption class="ph__bas"><span class="ph__etat"></span><button type="button" class="ph__suppr" data-retirer aria-label="Supprimer cette photo du téléphone"></button></figcaption>';
    f.querySelector('img').src = urlImage;
    f.querySelector('.ph__etat').textContent = texte;
    const modele = document.querySelector('[data-icone-suppr]');
    f.querySelector('.ph__suppr').innerHTML = modele ? modele.innerHTML : '×';
    return f;
}
function compterPhotos(racine) {
    const n = racine.querySelectorAll('[data-photo]:not(.ph--refus)').length;
    const requises = Number(racine.dataset.requises || 3);
    const nb = racine.querySelector('[data-nb-photos]');
    if (nb) nb.textContent = n;
    const barre = racine.querySelector('[data-barre]');
    if (barre) barre.style.width = `${Math.min(100, Math.round((n / requises) * 100))}%`;
    racine.querySelectorAll('[data-piece]').forEach((p) => {
        const k = p.querySelectorAll('[data-photo]:not(.ph--refus)').length;
        const z = p.querySelector('[data-piece-nb]');
        if (z) z.textContent = `${k} photo${k > 1 ? 's' : ''}`;
    });
}
function photoEnvoyee(cle, json) {
    const f = document.querySelector(`[data-photo="${cle}"]`);
    if (!f) return;
    f.className = 'ph ph--ok';
    const etatPhoto = f.querySelector('.ph__etat');
    if (etatPhoto) etatPhoto.textContent = 'Envoyée';
    const suppr = f.querySelector('[data-retirer]');
    if (suppr && json.delete_url) {
        suppr.removeAttribute('data-retirer');
        suppr.dataset.supprimer = json.delete_url;
        suppr.setAttribute('aria-label', 'Supprimer cette photo');
    }
}
function photoRefusee(cle, message) {
    const f = document.querySelector(`[data-photo="${cle}"]`);
    if (f) {
        f.className = 'ph ph--refus';
        const etatPhoto = f.querySelector('.ph__etat');
        if (etatPhoto) etatPhoto.textContent = `Refusée : ${message}`;
        const racine = f.closest('[data-photos]');
        if (racine) compterPhotos(racine);
    }
    erreur(`Photo refusée : ${message} Supprimez-la, puis reprenez-en une autre si besoin.`);
}
function initPhotos(racine) {
    const { mission } = racine.dataset;
    const url = racine.dataset.url;
    const max = Number(racine.dataset.max || 30);
    racine.addEventListener('change', async (e) => {
        const input = e.target.closest('[data-ajout]');
        if (!input || !input.files) return;
        const piece = input.closest('[data-piece]');
        const room = piece ? piece.dataset.piece : '';
        for (const fichier of Array.from(input.files)) {
            if (racine.querySelectorAll('[data-photo]:not(.ph--refus)').length >= max) { erreur(`${max} photos au plus par mission.`); break; }
            const blob = await alleger(fichier);
            const cle = idPhoto();
            const fig = figurePhoto(cle, URL.createObjectURL(blob), navigator.onLine ? 'Envoi…' : 'En attente', navigator.onLine ? 'ph--envoi' : 'ph--attente');
            input.closest('.ph--ajout').before(fig);
            const garde = await mettre({ cle, type: 'photo', mission, url, room, blob, utilisateur: moi(), version: nouvelleVersion(), cree: Date.now() });
            if (!garde) fig.querySelector('.ph__etat').textContent = 'Non gardée : restez sur la page';
        }
        input.value = '';
        compterPhotos(racine);
        envoyer();
    });
    racine.addEventListener('click', async (e) => {
        if (e.target.closest('[data-reessayer]')) { etat.probleme = null; envoyer(); return; }
        const retirerLocal = e.target.closest('[data-retirer]');
        if (retirerLocal) {
            const f = retirerLocal.closest('[data-photo]');
            await retirer(f.dataset.photo);
            f.remove();
            compterPhotos(racine);
            majEtat();
            return;
        }
        const suppr = e.target.closest('[data-supprimer]');
        if (!suppr) return;
        suppr.disabled = true;
        const r = await demanderJeton(mission);
        if (!r.token) {
            if (r.login) { etat.connexion = true; majEtat(); } else erreur(r.refus || 'Pas de réseau : la photo sera supprimable au retour du réseau.');
            suppr.disabled = false;
            return;
        }
        const donnees = new FormData();
        donnees.append('_token', r.token);
        try {
            const rep = await fetch(suppr.dataset.supprimer, { method: 'POST', body: donnees, credentials: 'same-origin', redirect: 'manual', headers: ENTETES });
            const json = await lireJson(rep);
            if (rep.ok && json && json.ok === true) { suppr.closest('.ph').remove(); compterPhotos(racine); return; }
            if (rep.type === 'opaqueredirect' || rep.status === 401) { etat.connexion = true; majEtat(); } else erreur((json && json.message) || 'Suppression impossible pour l’instant.');
        } catch (err) {
            erreur('Pas de réseau : la photo sera supprimable au retour du réseau.');
        }
        suppr.disabled = false;
    });
    // Photos encore sur le téléphone (page rechargée, ou rouverte sans réseau) : on les remontre.
    miens().then((items) => {
        items.filter((i) => i.type === 'photo' && String(i.mission) === String(mission)).forEach((i) => {
            if (racine.querySelector(`[data-photo="${i.cle}"]`)) return;
            const piece = Array.from(racine.querySelectorAll('[data-piece]')).find((p) => p.dataset.piece === (i.room || '')) || racine.querySelector('[data-piece]');
            const fig = i.refus
                ? figurePhoto(i.cle, URL.createObjectURL(i.blob), `Refusée : ${i.refus}`, 'ph--refus')
                : figurePhoto(i.cle, URL.createObjectURL(i.blob), 'En attente', 'ph--attente');
            const ajout = piece?.querySelector('.ph--ajout');
            if (ajout) { ajout.before(fig); return; }
            // Plus de case pour ajouter (fin envoyée) : la photo reste visible à part, supprimable.
            const locales = racine.querySelector('[data-grille-locales]');
            if (locales) { locales.append(fig); locales.closest('[data-locales]').hidden = false; }
        });
        compterPhotos(racine);
    });
}

// ---------------------------------------------------------------- terminer : glisser + vrai bouton
// Le rond suit le doigt sans transition (position posée à chaque image) ; la transition ne sert
// qu'au retour au départ et à l'accroche au bout. Le vrai bouton reste pour le clavier et les
// lecteurs d'écran. Un seul envoi : tout envoi suivant est bloqué tant que la page est là.
function initGlisser(racine) {
    const g = racine.querySelector('[data-glisser]');
    const form = racine.querySelector('[data-form-fin]');
    if (!g || !form) return;
    const poignee = g.querySelector('.glisser__poignee');
    const bouton = form.querySelector('[data-bouton-fin]');
    const boutonTxt = form.querySelector('[data-bouton-fin-txt]');
    const texteBouton = boutonTxt ? boutonTxt.textContent : '';
    let depart = null;
    let dx = 0;
    let image = 0;
    let envoiEnCours = false;
    const fin = () => Math.max(1, g.clientWidth - poignee.offsetWidth - 8);
    const poser = (x) => {
        dx = x;
        cancelAnimationFrame(image);
        image = requestAnimationFrame(() => {
            g.style.setProperty('--glisser-dx', `${dx}px`);
            g.style.setProperty('--glisser-p', String(Math.min(1, dx / fin())));
        });
    };
    const revenir = () => {
        g.classList.remove('tient', 'fait');
        g.classList.add('revient');
        poser(0);
        setTimeout(() => g.classList.remove('revient'), 500);
    };
    const accrocher = () => { g.classList.remove('tient', 'revient'); g.classList.add('fait'); poser(fin()); };

    poignee.addEventListener('pointerdown', (e) => {
        if (envoiEnCours || e.button > 0) return;
        depart = e.clientX - dx;
        g.classList.remove('revient');
        g.classList.add('tient');
        poignee.setPointerCapture(e.pointerId);
    });
    poignee.addEventListener('pointermove', (e) => {
        if (depart === null) return;
        poser(Math.max(0, Math.min(fin(), e.clientX - depart)));
    });
    const lacher = () => {
        if (depart === null) return;
        depart = null;
        if (dx >= fin() * 0.85 && form.reportValidity()) {
            accrocher();
            vibrer(30);
            form.requestSubmit(bouton || undefined);
            return;
        }
        revenir();
    };
    poignee.addEventListener('pointerup', lacher);
    poignee.addEventListener('pointercancel', lacher);
    poignee.addEventListener('lostpointercapture', lacher);

    // L'envoi part vraiment (aucune fenêtre ne l'a arrêté) : « Envoi en cours… » tout de suite,
    // et plus aucun second envoi.
    form.addEventListener('submit', (e) => {
        if (envoiEnCours) { e.preventDefault(); return; }
        if (e.defaultPrevented) return;
        envoiEnCours = true;
        accrocher();
        if (bouton) bouton.setAttribute('aria-busy', 'true');
        if (boutonTxt) boutonTxt.textContent = 'Envoi en cours…';
    });
    // Fenêtre « envois en attente » refermée sans envoyer : le rond revient au départ.
    document.getElementById('site-confirm')?.addEventListener('close', () => {
        if (form.dataset.confirmed !== '1' && !envoiEnCours) revenir();
    });
    // Retour arrière vers une page gardée en mémoire : tout redevient comme au départ.
    window.addEventListener('pageshow', (e) => {
        if (!e.persisted) return;
        envoiEnCours = false;
        delete form.dataset.confirmed;
        if (bouton) bouton.removeAttribute('aria-busy');
        if (boutonTxt) boutonTxt.textContent = texteBouton;
        revenir();
    });
}

// ---------------------------------------------------------------- fiche : étapes et codes
function initFiche(racine) {
    const etapes = racine.querySelectorAll('[data-etape]');
    etapes.forEach((s) => s.addEventListener('toggle', () => {
        if (s.open) etapes.forEach((o) => { if (o !== s) o.open = false; });
    }));
    racine.querySelectorAll('[data-code]').forEach((zone) => {
        const btn = zone.querySelector('[data-afficher]');
        const valeur = zone.querySelector('[data-valeur]');
        const masque = zone.querySelector('[data-masque]');
        let minuterie;
        const cacher = () => {
            valeur.hidden = true; masque.hidden = false;
            btn.setAttribute('aria-expanded', 'false');
            btn.querySelector('span').textContent = 'Afficher';
        };
        btn.addEventListener('click', () => {
            if (!valeur.hidden) { cacher(); return; }
            valeur.hidden = false; masque.hidden = true;
            btn.setAttribute('aria-expanded', 'true');
            btn.querySelector('span').textContent = 'Masquer';
            clearTimeout(minuterie);
            minuterie = setTimeout(cacher, 60000);
        });
        document.addEventListener('visibilitychange', () => { if (document.hidden) cacher(); });
    });
}

// ---------------------------------------------------------------- assistant « Problème »
function initAssistant(racine) {
    const pas = Array.from(racine.querySelectorAll('[data-pas]'));
    if (pas.length < 3) return;
    const barre = racine.querySelectorAll('[data-etapes-barre] i');
    const plusieurs = pas[0].querySelectorAll('a.tuile').length > 1;
    let courant = plusieurs ? 0 : 1;
    const montrer = (n) => {
        courant = n;
        pas.forEach((p, i) => { p.hidden = i !== n; });
        barre.forEach((b, i) => b.classList.toggle('on', i <= n));
        pas[n].querySelector('h2')?.focus?.();
    };
    pas.forEach((p) => p.querySelector('h2')?.setAttribute('tabindex', '-1'));
    racine.querySelectorAll('[data-suivant], [data-precedent], [data-nav]').forEach((b) => { b.hidden = false; });
    if (!plusieurs) racine.querySelector('[data-pas="2"] [data-precedent]')?.setAttribute('hidden', '');
    racine.addEventListener('click', (e) => {
        if (e.target.closest('[data-suivant]')) {
            if (courant === 1 && !racine.querySelector('[data-pas="2"] input:checked')) {
                racine.querySelector('[data-pas="2"] input')?.focus();
                return;
            }
            montrer(Math.min(2, courant + 1));
        } else if (e.target.closest('[data-precedent]')) {
            montrer(Math.max(plusieurs ? 0 : 1, courant - 1));
        }
    });
    racine.querySelectorAll('.tuile--radio input').forEach((i) => i.addEventListener('change', () => {
        racine.querySelectorAll('.tuile--radio').forEach((t) => t.setAttribute('aria-pressed', t.contains(i) ? 'true' : 'false'));
    }));
    montrer(courant);
}

// ---------------------------------------------------------------- déconnexion volontaire
// Seule une déconnexion volontaire efface les envois de l'agent, après avertissement s'il en reste.
// Une session expirée n'efface jamais rien. Les envois d'un autre agent restent (ils ne sont ni
// montrés ni envoyés) : on ne les efface que par le bouton « Les effacer », après avertissement.
function initDeconnexion() {
    document.querySelectorAll('form.logout-form').forEach((form) => form.addEventListener('submit', async (e) => {
        if (form.dataset.pret) return;
        // La fenêtre du site pose la question : on attend sa réponse (elle renvoie le formulaire).
        if (form.hasAttribute('data-confirm') && form.dataset.confirmed !== '1') return;
        e.preventDefault();
        const lesMiens = await miens();
        if (lesMiens.length > 0 && form.dataset.confirmed !== '1') {
            form.dataset.confirm = `En attente d’envoi : ${decrire(lesMiens)}. Si vous vous déconnectez, ces éléments seront effacés de ce téléphone et perdus.`;
            form.dataset.confirmTitle = 'Se déconnecter ?';
            form.dataset.confirmOk = 'Se déconnecter quand même';
            form.dataset.confirmBack = 'Rester connecté';
            form.setAttribute('data-confirm-danger', '');
            form.requestSubmit();
            return;
        }
        for (const i of lesMiens) await retirer(i.cle);
        if ((await tout()).length === 0) await supprimerBase();
        try { if ('caches' in window) { for (const k of await caches.keys()) await caches.delete(k); } } catch (err) { /* rien */ }
        try { sessionStorage.clear(); } catch (err) { /* rien */ }
        form.dataset.pret = '1';
        form.submit();
    }));
}

// ---------------------------------------------------------------- ouverture d'une page
// Test iPhone du LOT 3 : à l'ouverture par un lien (pas au retour arrière ni au rechargement), la
// page commence tout en haut, pour que le lien de retour soit entier sous le bandeau vert.
function hautDePage() {
    const nav = performance.getEntriesByType?.('navigation')?.[0];
    if (window.location.hash || (nav && nav.type !== 'navigate')) return;
    window.scrollTo(0, 0);
}

// ---------------------------------------------------------------- démarrage
async function demarrer() {
    if (!document.body.classList.contains('espace-agent') || moi() === '') return;
    // LOT 12, partie 1 : retour sur la checklist après « Problème » ou « Photos » : même tâche, même place.
    const checklist = document.querySelector('[data-checklist]');
    if (!(checklist && reprendrePlace(checklist.dataset.mission))) hautDePage();
    await verifierStockage();
    document.querySelectorAll('[data-checklist]').forEach(initChecklist);
    document.querySelectorAll('[data-photos]').forEach(initPhotos);
    document.querySelectorAll('[data-terminer]').forEach(initGlisser);
    document.querySelectorAll('[data-terminer] [data-reessayer]').forEach((b) => b.addEventListener('click', () => { etat.probleme = null; envoyer(); }));
    document.querySelectorAll('.mission-sheet').forEach(initFiche);
    document.querySelectorAll('[data-assistant]').forEach(initAssistant);
    reprendreTexteProbleme();
    initDeconnexion();
    window.addEventListener('online', envoyer);
    window.addEventListener('offline', majEtat);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) envoyer(); });
    setInterval(async () => { if (aEnvoyer(await miens()).length > 0) envoyer(); }, 20000);
    envoyer();
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', demarrer);
else demarrer();

// Pour les tests dans le navigateur (aucune donnée sensible) : état de la file.
window.dpAgentFile = { tout, miens, autres, envoyer };

export { alleger };
