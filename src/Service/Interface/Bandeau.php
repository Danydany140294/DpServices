<?php

namespace App\Service\Interface;

use App\Entity\Property;
use App\Entity\User;
use App\Service\Time\LocalTime;
use Symfony\Component\Asset\Packages;

/**
 * A4 (27/12/2026) : bandeau du haut partagé par l'agent et le propriétaire (maquette A1 a).
 * Bonjour selon l'heure de la personne (son secteur), date, ambiance du moment, photo du logement
 * de la mission en cours ou de la prochaine. L'information utile est choisie par chaque espace.
 */
final class Bandeau
{
    public function __construct(private readonly LocalTime $time, private readonly Packages $assets)
    {
    }

    /**
     * @param array{titre: string, texte?: ?string, lien?: ?string, lien_texte?: ?string}|null $info
     * @param array{fait: int, total: int}|null                                                $avancement
     *
     * @return array<string, mixed>
     */
    public function pour(User $user, ?Property $logement, ?array $info, ?array $avancement = null): array
    {
        $zone = $this->time->zoneForUser($user);
        $maintenant = $this->time->now($zone);
        $h = (int) $maintenant->format('G');
        [$bonjour, $moment] = match (true) {
            $h >= 5 && $h < 12 => ['Bonjour', 'matin'],
            $h >= 12 && $h < 18 => ['Bonjour', 'journee'],
            $h >= 18 && $h < 22 => ['Bonsoir', 'soir'],
            default => ['Bonsoir', 'nuit'],
        };
        $prenom = trim((string) $user->getFirstname());
        $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
        $mois = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

        return [
            'bonjour' => $bonjour,
            'prenom' => $prenom,
            'moment' => $moment,
            'date' => $jours[(int) $maintenant->format('w')].' '.$maintenant->format('j').' '.$mois[(int) $maintenant->format('n') - 1],
            'photo' => $logement?->getPhoto() ? $this->assets->getUrl('uploads/properties/'.$logement->getPhoto()) : null,
            'logement' => $logement,
            'info' => $info,
            'avancement' => $avancement,
        ];
    }
}
