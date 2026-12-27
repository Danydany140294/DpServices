/*
 * Comportements communs du lot 2 (sans bibliothèque).
 * Sans JavaScript, tout reste utilisable : le menu s'ouvre par son ancre (#volet-menu),
 * les messages restent affichés, les formulaires partent normalement.
 */
const reduit = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/* ---------- Panneaux : volet du menu et cloche ---------- */
function panneau(id) {
    const el = document.getElementById(id);
    if (!el) {
        return null;
    }
    let declencheur = null;
    const focusables = () => [...el.querySelectorAll('a[href], button:not([disabled]), input, select, textarea, [tabindex]:not([tabindex="-1"])')]
        .filter((n) => n.offsetParent !== null);
    const boutons = () => document.querySelectorAll(`[aria-controls="${id}"]`);
    const ouvrir = (source) => {
        declencheur = source || document.activeElement;
        el.hidden = false;
        el.classList.add('is-open');
        el.setAttribute('aria-hidden', 'false');
        boutons().forEach((b) => b.setAttribute('aria-expanded', 'true'));
        document.documentElement.classList.add('panneau-ouvert');
        const cible = el.querySelector('[data-focus-initial]') || focusables()[0];
        if (cible) {
            cible.focus();
        }
    };
    const fermer = () => {
        el.classList.remove('is-open');
        el.setAttribute('aria-hidden', 'true');
        boutons().forEach((b) => b.setAttribute('aria-expanded', 'false'));
        document.documentElement.classList.remove('panneau-ouvert');
        if (window.location.hash === `#${id}`) {
            history.replaceState(null, '', window.location.pathname + window.location.search);
        }
        if (declencheur && typeof declencheur.focus === 'function') {
            declencheur.focus();
        }
    };
    el.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            e.preventDefault();
            fermer();
        }
        if (e.key === 'Tab') {
            const f = focusables();
            if (!f.length) {
                return;
            }
            if (e.shiftKey && document.activeElement === f[0]) {
                e.preventDefault();
                f[f.length - 1].focus();
            } else if (!e.shiftKey && document.activeElement === f[f.length - 1]) {
                e.preventDefault();
                f[0].focus();
            }
        }
    });
    el.querySelectorAll('[data-fermer]').forEach((b) => b.addEventListener('click', (e) => {
        e.preventDefault();
        fermer();
    }));
    boutons().forEach((b) => b.addEventListener('click', (e) => {
        e.preventDefault();
        if (el.classList.contains('is-open')) {
            fermer();
        } else {
            ouvrir(b);
        }
    }));
    // Le menu ne reste pas ouvert quand l'écran passe en mode ordinateur (menu latéral visible).
    window.matchMedia('(min-width: 1024px)').addEventListener('change', (m) => {
        if (m.matches && el.classList.contains('is-open') && el.dataset.panneau === 'menu') {
            fermer();
        }
    });
    return { ouvrir, fermer };
}

/* ---------- Messages : une réussite disparaît seule, une erreur reste ---------- */
function messages() {
    document.querySelectorAll('[data-message]').forEach((m) => {
        const fermer = () => {
            if (reduit()) {
                m.remove();
                return;
            }
            m.classList.add('is-partant');
            m.addEventListener('animationend', () => m.remove(), { once: true });
        };
        const bouton = m.querySelector('[data-message-fermer]');
        if (bouton) {
            bouton.addEventListener('click', fermer);
        }
        if (m.dataset.message === 'auto') {
            let reste = 7000;
            let debut = Date.now();
            let minuteur = setTimeout(fermer, reste);
            // On laisse le temps de lire : pause tant que la souris ou le focus est sur le message.
            const pause = () => {
                clearTimeout(minuteur);
                reste -= Date.now() - debut;
            };
            const reprise = () => {
                debut = Date.now();
                minuteur = setTimeout(fermer, Math.max(reste, 2000));
            };
            m.addEventListener('mouseenter', pause);
            m.addEventListener('mouseleave', reprise);
            m.addEventListener('focusin', pause);
            m.addEventListener('focusout', reprise);
        }
    });
}

/* ---------- Mot de passe : afficher / masquer ---------- */
function motsDePasse() {
    document.querySelectorAll('[data-voir-mdp]').forEach((b) => {
        b.hidden = false;
        b.addEventListener('click', () => {
            const champ = b.parentNode.querySelector('input');
            const voir = champ.type === 'password';
            champ.type = voir ? 'text' : 'password';
            b.setAttribute('aria-pressed', voir ? 'true' : 'false');
            b.setAttribute('aria-label', voir ? 'Masquer le mot de passe' : 'Afficher le mot de passe');
            b.querySelectorAll('[data-etat]').forEach((i) => {
                i.hidden = i.dataset.etat !== (voir ? 'visible' : 'cache');
            });
        });
    });
    // Règles du nouveau mot de passe, vérifiées pendant la frappe (le serveur reste seul juge).
    document.querySelectorAll('[data-regles-mdp]').forEach((f) => {
        const a = f.querySelector('[data-mdp="1"]');
        const b = f.querySelector('[data-mdp="2"]');
        const min = parseInt(a.getAttribute('minlength') || '12', 10);
        const maj = () => {
            const r1 = f.querySelector('[data-regle="longueur"]');
            const r2 = f.querySelector('[data-regle="identiques"]');
            r1.classList.toggle('ok', a.value.length >= min);
            r2.classList.toggle('ok', a.value.length > 0 && a.value === b.value);
        };
        a.addEventListener('input', maj);
        b.addEventListener('input', maj);
    });
}

/* ---------- Carrousel de la connexion ----------
   Lot 2 (dernière retouche) : aucune commande sur cette page. Les photos défilent doucement
   (fondu de 1,6 s, une photo toutes les 7 s) et s'arrêtent pour de bon dès que la personne
   touche, clique ou écrit dans le formulaire. Elles restent fixes avec « réduire les animations »
   et quand l'onglet est caché. Le futur carrousel du propriétaire (lot 5) aura ses propres commandes. */
function carrousel() {
    const c = document.querySelector('[data-carrousel]');
    if (!c) {
        return;
    }
    const vues = [...c.querySelectorAll('.carrousel__vue')];
    if (vues.length < 2) {
        return;
    }
    let i = 0;
    let arrete = reduit();
    let minuteur = null;
    // Les autres photos ne se chargent qu'après la page (la première est déjà là).
    const charge = (vue) => {
        const img = vue.querySelector('img[data-src]');
        if (img) {
            if (img.dataset.srcset) {
                img.srcset = img.dataset.srcset;
            }
            img.src = img.dataset.src;
            img.removeAttribute('data-src');
        }
    };
    const montre = (n) => {
        i = (n + vues.length) % vues.length;
        charge(vues[i]);
        charge(vues[(i + 1) % vues.length]);
        vues.forEach((v, k) => {
            v.classList.toggle('is-active', k === i);
        });
    };
    const programme = () => {
        clearTimeout(minuteur);
        if (!arrete && !document.hidden) {
            minuteur = setTimeout(() => {
                montre(i + 1);
                programme();
            }, 7000);
        }
    };
    const arreter = () => {
        arrete = true;
        clearTimeout(minuteur);
    };
    // La personne utilise le formulaire : la photo ne bouge plus.
    const zone = c.closest('.cx') || document;
    ['pointerdown', 'keydown', 'input', 'focusin'].forEach((type) => {
        zone.addEventListener(type, (e) => {
            if (e.target.closest && e.target.closest('form')) {
                arreter();
            }
        }, { passive: true });
    });
    // Onglet caché : rien ne tourne ; au retour on reprend, sauf si la personne a commencé à remplir.
    document.addEventListener('visibilitychange', programme);
    window.addEventListener('load', () => {
        charge(vues[1]);
    });
    montre(0);
    programme();
}

document.addEventListener('DOMContentLoaded', () => {
    panneau('volet-menu');
    panneau('cloche');
    messages();
    motsDePasse();
    carrousel();
});

/* ---------- Paramètres : choisir une photo du site, avec aperçu du cadrage ---------- */
function apercuPhotoSite() {
    const f = document.querySelector('[data-photo-ajout]');
    if (!f) {
        return;
    }
    const champ = f.querySelector('input[type="file"]');
    const nom = f.querySelector('[data-photo-nom]');
    const apercu = f.querySelector('[data-photo-apercu]');
    const images = [...f.querySelectorAll('[data-photo-image]')];
    const positions = { centre: '50% 50%', haut: '50% 22%', bas: '50% 78%', gauche: '28% 50%', droite: '72% 50%' };
    let url = null;
    const cadre = () => {
        const p = f.querySelector('input[name="point"]:checked');
        images.forEach((img) => {
            img.style.objectPosition = positions[p ? p.value : 'centre'];
        });
    };
    champ.addEventListener('change', () => {
        const fichier = champ.files && champ.files[0];
        if (url) {
            URL.revokeObjectURL(url);
            url = null;
        }
        if (!fichier) {
            nom.textContent = 'Choisir une photo';
            apercu.hidden = true;
            return;
        }
        nom.textContent = fichier.name;
        url = URL.createObjectURL(fichier);
        images.forEach((img) => {
            img.src = url;
        });
        apercu.hidden = false;
        cadre();
    });
    f.querySelectorAll('input[name="point"]').forEach((r) => r.addEventListener('change', cadre));
}

document.addEventListener('DOMContentLoaded', apercuPhotoSite);

// LOT 6 : menus « Plus » des cartes. Un seul ouvert à la fois ; Échap ou un clic ailleurs le ferme
// et rend le focus au bouton. <details>/<summary> reste utilisable au clavier sans JavaScript.
(() => {
  const menus = () => document.querySelectorAll('details[data-menu-plus][open]');
  document.addEventListener('toggle', (e) => {
    const d = e.target;
    if (!(d instanceof HTMLDetailsElement) || !d.hasAttribute('data-menu-plus') || !d.open) return;
    menus().forEach((m) => { if (m !== d) m.open = false; });
    d.querySelector('.dem-plus__menu a, .dem-plus__menu button')?.focus();
  }, true);
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape') return;
    menus().forEach((m) => { m.open = false; m.querySelector('summary')?.focus(); });
  });
  document.addEventListener('click', (e) => {
    menus().forEach((m) => { if (!m.contains(e.target)) m.open = false; });
  });
})();

// LOT 7, choix 7.2 B : un formulaire [data-garde] modifié prévient avant de quitter la page.
// Rien n'est affiché comme « enregistré » ici : seul le message du serveur, après l'envoi, le dit.
document.querySelectorAll('form[data-garde]').forEach((form) => {
  const etat = form.querySelector('[data-garde-etat]');
  const initial = new FormData(form);
  const signature = (fd) => JSON.stringify([...fd.entries()].filter(([k, v]) => !k.endsWith('[_token]') && !(v instanceof File)));
  const depart = signature(initial);
  let modifie = false;
  const maj = () => {
    modifie = signature(new FormData(form)) !== depart;
    if (etat) {
      etat.classList.toggle('modifie', modifie);
      if (modifie) etat.textContent = 'Modifications non enregistrées.';
    }
  };
  form.addEventListener('input', maj);
  form.addEventListener('change', maj);
  form.addEventListener('submit', () => { modifie = false; if (etat) etat.textContent = 'Envoi en cours…'; });
  window.addEventListener('beforeunload', (e) => { if (modifie) { e.preventDefault(); e.returnValue = ''; } });
});

// Lot 11, partie 4 : remplit seulement les cases vides avec le texte proposé (rien n'est enregistré
// sans « Enregistrer » ; l'événement input prévient la garde du formulaire).
document.querySelectorAll('[data-reprendre-proposes]').forEach((bouton) => {
  const zone = document.querySelector(bouton.dataset.reprendreProposes);
  if (!zone) return;
  bouton.addEventListener('click', () => {
    let premier = null;
    zone.querySelectorAll('input[data-propose]').forEach((champ) => {
      if ('' === champ.value.trim() && '' !== champ.dataset.propose) {
        champ.value = champ.dataset.propose;
        champ.dispatchEvent(new Event('input', { bubbles: true }));
        premier ??= champ;
      }
    });
    (premier ?? zone.querySelector('input[data-propose]'))?.focus();
  });
});

// LOT 12 : message de la démo fermé d'un geste. Cookie de session (aucune date d'expiration) : il reste fermé
// sur toutes les pages jusqu'à la fin de la visite, et le serveur ne l'envoie plus (rien ne clignote au chargement).
document.addEventListener('click', (e) => {
    const bouton = e.target.closest('[data-demo-bandeau-fermer]');
    if (!bouton) return;
    const sur = window.location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `dp_demo_bandeau=ferme; path=/; SameSite=Lax${sur}`;
    bouton.closest('[data-demo-bandeau]')?.remove();
    // Le focus ne se perd pas : il passe au contenu de la page.
    document.getElementById('contenu')?.focus({ preventScroll: true });
});
