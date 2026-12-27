<?php

namespace App\Service;

use App\Entity\Devis;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

class DevisPdfService
{
    public function __construct(
        private Environment $twig,
        private Company\CompanySettingsProvider $company,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {
    }

    /**
     * Options Dompdf verrouillées : aucune ressource distante (un texte saisi
     * contenant <img src="http://..."> ne déclenche aucun appel réseau), aucun
     * PHP embarqué, accès disque limité au dossier public du projet.
     */
    public function createOptions(): Options
    {
        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot([$this->projectDir.'/public']);

        return $options;
    }

    /**
     * Partie 2 a : tout ce que le gabarit imprime. Logo : fichier local hors de Git (public/assets/images),
     * absent = rien d'imprimé. Validité : celle figée à la création, sinon date + durée de Paramètres.
     *
     * @return array<string, mixed>
     */
    public function variables(Devis $devis): array
    {
        $c = $this->company->get();
        $logo = $this->projectDir.'/public/assets/images/logo-ovale-240.png';

        return [
            'devis' => $devis,
            'company' => $c,
            'logo' => is_file($logo) ? $logo : null,
            'tva_applicable' => \App\Service\Devis\CoordonneesDevis::tvaApplicable($c),
            'valable_jusqu_au' => $devis->getValableJusquAu() ?? ($devis->getCreatedAt() ?? new \DateTimeImmutable())->modify(sprintf('+%d days', $c->getQuoteValidityDays())),
        ];
    }

    public function generer(Devis $devis): string
    {
        $dompdf = new Dompdf($this->createOptions());

        $html = $this->twig->render('devis/pdf.html.twig', $this->variables($devis));

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }
}
