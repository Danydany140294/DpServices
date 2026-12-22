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
        private \App\Service\Company\CompanySettingsProvider $company,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
    ) {}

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

    public function generer(Devis $devis): string
    {
        $dompdf = new Dompdf($this->createOptions());

        $html = $this->twig->render('devis/pdf.html.twig', [
            'devis' => $devis,
            'company' => $this->company->get(),
        ]);

        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }
}
