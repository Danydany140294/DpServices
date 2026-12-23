<?php

namespace App\Service\Company;

use App\Entity\CompanySettings;
use App\Service\ActivityLogService;
use Doctrine\ORM\EntityManagerInterface;

/** Partie 2 a : lit les coordonnées de l'entreprise (valeurs par défaut si rien n'est enregistré). */
class CompanySettingsProvider
{
    public const LABELS = [
        'name' => 'Nom', 'phone' => 'Téléphone', 'email' => 'E-mail', 'address' => 'Adresse',
        'siret' => 'SIRET', 'tagline' => 'Accroche', 'vatMention' => 'Mention TVA',
        'quoteValidityDays' => 'Validité des devis (jours)', 'emailSignature' => 'Signature des e-mails',
        'monthlyReportAutoSend' => 'Envoi automatique des rapports mensuels',
        'defaultService' => 'Prestation par défaut (Google Agenda)',
        'quoteReminderEnabled' => 'Relances automatiques des devis', 'quoteReminderFirstDays' => 'Première relance (jours)', 'quoteReminderSecondDays' => 'Seconde relance (jours)',
    ];

    private ?CompanySettings $cached = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ActivityLogService $journal,
    ) {
    }

    public function get(): CompanySettings
    {
        return $this->cached ??= $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID) ?? new CompanySettings();
    }

    /**
     * Enregistre et note chaque champ changé (ancienne → nouvelle valeur).
     *
     * @param array<string, string|int|null> $before
     */
    public function save(CompanySettings $settings, array $before): void
    {
        $changes = [];
        foreach ($settings->toArray() as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $changes[] = sprintf('%s : « %s » → « %s »', self::LABELS[$field], (string) ($before[$field] ?? ''), (string) $value);
            }
        }
        if ([] === $changes) {
            return;
        }
        $settings->setUpdatedAt(new \DateTimeImmutable());
        if (!$this->em->contains($settings)) {
            $this->em->persist($settings);
        }
        $this->em->flush();
        $this->cached = $settings;
        $this->journal->log('Paramètres de l\'entreprise modifiés', implode(' ; ', $changes));
    }
}
