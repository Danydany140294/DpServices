<?php

namespace App\Tests\Functional\Monitoring;

use App\Entity\Notification;
use App\Entity\User;
use App\Service\Monitoring\CriticalErrorAlertHandler;
use App\Tests\Support\AppWebTestCase;
use Psr\Log\LoggerInterface;

/** Point E30 : erreur critique => alerte aux admins, sans secret ni avalanche. */
final class CriticalErrorAlertTest extends AppWebTestCase
{
    private User $admin;
    private LoggerInterface $log;

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get('cache.app')->clear();
        $this->admin = $this->createUser('ROLE_ADMIN');
        $this->createUser('ROLE_ADMIN', ['active' => false]);
        $this->log = static::getContainer()->get(LoggerInterface::class);
    }

    public function testCriticalErrorAlertsActiveAdminsWithoutSecret(): void
    {
        $this->log->critical('Uncaught PHP Exception', ['exception' => $this->boom('connexion postgresql://dp:motdepasse-secret@db refusée')]);
        $alerts = $this->alerts();
        self::assertCount(1, $alerts);
        self::assertStringContainsString('RuntimeException', $alerts[0]->getMessage());
        self::assertStringContainsString('CriticalErrorAlertTest.php', $alerts[0]->getMessage());
        self::assertStringNotContainsString('motdepasse-secret', $alerts[0]->getMessage());
        self::assertStringNotContainsString('postgresql', $alerts[0]->getMessage());
        self::assertCount(1, $this->em->getRepository(Notification::class)->findBy(['type' => Notification::TYPE_CRITICAL_ERROR]), 'admin désactivé non prévenu');
    }

    public function testSameErrorAlertsOnlyOncePerHourAndTotalIsCapped(): void
    {
        for ($i = 0; $i < 3; ++$i) {
            $this->log->critical('x', ['exception' => $this->boom('même erreur')]);
        }
        self::assertCount(1, $this->alerts(), 'même erreur : une alerte');

        foreach ([new \LogicException('a'), new \DomainException('b'), new \LengthException('c'), new \RangeException('d'), new \UnexpectedValueException('e'), new \OverflowException('f')] as $e) {
            $this->log->critical('x', ['exception' => $e]);
        }
        self::assertCount(CriticalErrorAlertHandler::MAX_PER_HOUR, $this->alerts(), 'au plus '.CriticalErrorAlertHandler::MAX_PER_HOUR.' alertes par heure');
    }

    public function testLowerLevelsDoNotAlert(): void
    {
        $this->log->error('erreur ordinaire', ['exception' => $this->boom('x')]);
        $this->log->warning('avertissement');
        self::assertCount(0, $this->alerts());
    }

    /** @return list<Notification> */
    private function alerts(): array
    {
        return $this->em->getRepository(Notification::class)->findBy(['recipient' => $this->admin->getId(), 'type' => Notification::TYPE_CRITICAL_ERROR]);
    }

    private function boom(string $message): \RuntimeException
    {
        return new \RuntimeException($message);
    }
}
