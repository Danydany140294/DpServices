<?php

namespace App\Service\Ai;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Session 3, point 33 : plafond QUOTIDIEN d'appels réels à Mistral (journée de Paris),
 * réglable par MISTRAL_MAX_CALLS_PER_DAY. 0 = aucun appel autorisé.
 *
 * Compteur dans le cache de l'application : il repart à zéro chaque jour, et aussi
 * si le cache est vidé (déploiement). Dans le pire cas, une journée compte double :
 * acceptable pour un garde-fou de coût (voir « À DÉCIDER »).
 */
final class MistralDailyQuota
{
    public function __construct(
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $cache,
        #[Autowire('%env(int:MISTRAL_MAX_CALLS_PER_DAY)%')]
        private readonly int $maxPerDay,
    ) {
    }

    public function max(): int
    {
        return max(0, $this->maxPerDay);
    }

    /** Compte un appel s'il reste de la place aujourd'hui ; faux si le plafond est atteint. */
    public function tryConsume(): bool
    {
        $item = $this->cache->getItem('mistral_calls_'.(new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('Ymd'));
        $used = $item->isHit() ? (int) $item->get() : 0;
        if ($used >= $this->max()) {
            return false;
        }
        $item->set($used + 1);
        $item->expiresAfter(2 * 86400);
        $this->cache->save($item);

        return true;
    }
}
