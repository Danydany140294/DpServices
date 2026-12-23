<?php

namespace App\Service\Monitoring;

use App\Entity\Notification;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Point E30 : une erreur critique (page en erreur 500, exception non rattrapée…)
 * prévient les administrateurs dans l'application.
 *
 * - Sans secret : seulement la classe d'erreur, le fichier et la ligne (jamais le
 *   message de l'exception, qui peut contenir une requête SQL, une adresse ou une clé).
 * - Sans avalanche : la même erreur (même classe, fichier, ligne) ne prévient
 *   qu'une fois par heure, et au plus MAX_PER_HOUR alertes toutes erreurs confondues.
 * - Écrit directement en base (DBAL) : fonctionne même si Doctrine ORM est en panne,
 *   et ne fait jamais échouer la page.
 * Actif en production et en test seulement (config/packages/monolog.yaml).
 */
final class CriticalErrorAlertHandler extends AbstractProcessingHandler
{
    public const MAX_PER_HOUR = 5;
    private const LINK = '/admin/sync-status';
    private static bool $busy = false;

    public function __construct(
        // Registre, pas la connexion : la connexion n'est ouverte qu'au moment
        // d'écrire une alerte (l'ouvrir dès la création du journal casse l'isolation
        // des tests et ouvre une connexion inutile à chaque requête).
        private readonly ManagerRegistry $doctrine,
        #[Autowire(service: 'cache.app')]
        private readonly CacheItemPoolInterface $cache,
    ) {
        parent::__construct(Level::Critical, true);
    }

    protected function write(LogRecord $record): void
    {
        if (self::$busy) {
            return;
        }
        self::$busy = true;
        try {
            $exception = $record->context['exception'] ?? null;
            $where = $exception instanceof \Throwable
                ? sprintf('%s (%s:%d)', (new \ReflectionClass($exception))->getShortName(), basename($exception->getFile()), $exception->getLine())
                : sprintf('canal %s', $record->channel);
            if (!$this->allowed($where)) {
                return;
            }
            $message = sprintf('Erreur critique le %s : %s. Détail dans les journaux du serveur.', $record->datetime->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d/m/Y à H:i'), $where);
            $connection = $this->doctrine->getConnection();
            \assert($connection instanceof Connection);
            foreach ($this->adminIds($connection) as $id) {
                $connection->insert('notification', [
                    'recipient_id' => $id,
                    'type' => Notification::TYPE_CRITICAL_ERROR,
                    'message' => $message,
                    'link' => self::LINK,
                    'is_read' => false,
                    'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                ], ['is_read' => ParameterType::BOOLEAN]);
            }
        } catch (\Throwable) {
            // Une alerte ne doit jamais aggraver la panne.
        } finally {
            self::$busy = false;
        }
    }

    private function allowed(string $fingerprint): bool
    {
        $same = $this->cache->getItem('critical_alert_'.md5($fingerprint));
        if ($same->isHit()) {
            return false;
        }
        $budget = $this->cache->getItem('critical_alert_budget_'.date('YmdH'));
        $used = (int) ($budget->isHit() ? $budget->get() : 0);
        if ($used >= self::MAX_PER_HOUR) {
            return false;
        }
        $this->cache->save($same->set(1)->expiresAfter(3600));
        $this->cache->save($budget->set($used + 1)->expiresAfter(3600));

        return true;
    }

    /** @return list<int> */
    private function adminIds(Connection $connection): array
    {
        $ids = [];
        foreach ($connection->fetchAllAssociative('SELECT id, roles FROM "user" WHERE active = true') as $row) {
            $roles = json_decode((string) $row['roles'], true);
            if (is_array($roles) && in_array('ROLE_ADMIN', $roles, true)) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }
}
