// LOT 9 (27/12/2026) : application installée, hors connexion.
// Règle : on ne garde JAMAIS une page privée, un code d'accès ou une photo. Seuls sont gardés les fichiers
// publics de l'application (styles, scripts, polices, icônes) et une page « hors connexion » sans donnée.
// Toutes les pages et toutes les données passent par le réseau ; sans réseau, la page « hors connexion » s'affiche.
// Le nom du cache change à chaque version : l'ancien cache (qui pouvait contenir « / ») est effacé.
const CACHE = 'dp-services-v2';
const HORS_LIGNE = '/hors-ligne.html';
const A_L_AVANCE = [HORS_LIGNE, '/manifest.json', '/icons/icone-dp-192.png'];
// Fichiers publics, identiques pour tout le monde (noms versionnés par Webpack Encore).
const PUBLICS = [/^\/build\//, /^\/icons\//, /^\/fonts\//];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(A_L_AVANCE)));
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((noms) => Promise.all(noms.filter((n) => n !== CACHE).map((n) => caches.delete(n))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;
    if (req.method !== 'GET') {
        return; // envois, déconnexion… : jamais touchés
    }
    const url = new URL(req.url);
    if (url.origin !== self.location.origin) {
        return;
    }
    if (req.mode === 'navigate') {
        // Pages : toujours le réseau, jamais gardées. Sans réseau : page « hors connexion ».
        event.respondWith(fetch(req).catch(() => caches.match(HORS_LIGNE)));
        return;
    }
    if (PUBLICS.some((motif) => motif.test(url.pathname))) {
        event.respondWith(
            caches.match(req).then((garde) => garde || fetch(req).then((rep) => {
                if (rep.ok && rep.type === 'basic') {
                    const copie = rep.clone();
                    caches.open(CACHE).then((cache) => cache.put(req, copie));
                }
                return rep;
            }))
        );
    }
    // Tout le reste (données, photos, jetons) : réseau seulement, rien n'est gardé.
});
