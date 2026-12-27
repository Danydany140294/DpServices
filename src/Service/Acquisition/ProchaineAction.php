<?php

namespace App\Service\Acquisition;

use App\Service\Company\CompanySettingsProvider;
use App\Service\Time\LocalTime;

/**
 * SUITE B2 : après un appel, un e-mail, un SMS, une réunion ou un devis, la prochaine action proposée et sa date.
 * C'est une proposition : l'administrateur la confirme ou la change (la date saisie dans le formulaire passe toujours avant).
 * Résultat « Négatif » : aucune action (le prospect est perdu, avec sa raison).
 */
final class ProchaineAction
{
    public function __construct(
        private readonly LocalTime $time,
        private readonly CompanySettingsProvider $company,
    ) {
    }

    /** @return array{libelle: string, date: \DateTimeImmutable}|null */
    public function suggerer(string $type, ?string $resultat): ?array
    {
        if ('NEGATIVE' === $resultat) {
            return null;
        }
        [$libelle, $jours] = match (true) {
            'QUOTE' === $type => ['Relancer le devis', max(1, $this->company->get()->getQuoteReminderFirstDays())],
            'POSITIVE' === $resultat && in_array($type, ['CALL', 'MEETING'], true) => ['Envoyer un devis', 1],
            'MEETING' === $type => ['Envoyer un devis', 1],
            'CALLBACK' === $resultat => ['Rappeler', 2],
            'NO_ANSWER' === $resultat => ['CALL' === $type ? 'Rappeler' : 'Appeler', 2],
            'EMAIL' === $type => ['Relancer par téléphone', 3],
            'SMS' === $type => ['Appeler', 2],
            default => ['Rappeler', 3],
        };

        return ['libelle' => $libelle, 'date' => $this->ouvre($this->time->today()->modify('+'.$jours.' days'))];
    }

    /** Une relance le dimanche est repoussée au lundi. */
    private function ouvre(\DateTimeImmutable $jour): \DateTimeImmutable
    {
        return '7' === $jour->format('N') ? $jour->modify('+1 day') : $jour;
    }
}
