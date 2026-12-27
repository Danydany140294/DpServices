<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Repository\LeadCategoryRepository;
use App\Repository\LeadRepository;
use App\Service\Acquisition\Doublons;
use App\Service\ActivityLogService;
use App\Service\Import\ImportException;
use App\Service\Import\SpreadsheetRowReader;
use App\Service\ScoringService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Import de prospects en deux temps : analyse du fichier avec aperçu (lignes
 * à importer, doublons, lignes rejetées et pourquoi), puis confirmation.
 * Rien n'est écrit en base avant la confirmation. Le rapport des lignes
 * rejetées est téléchargeable en CSV.
 */
#[Route('/acquisition/import-file')]
#[IsGranted('ROLE_ADMIN')]
class LeadImportController extends AbstractController
{
    use CsrfGuardTrait;

    public function __construct(private readonly Doublons $doublons)
    {
    }

    private const SESSION_KEY = 'lead_import_preview';

    private const TYPES = [
        'professionnel' => Lead::TYPE_PROFESSIONAL, 'pro' => Lead::TYPE_PROFESSIONAL, 'entreprise' => Lead::TYPE_PROFESSIONAL, 'professional' => Lead::TYPE_PROFESSIONAL,
        'particulier' => Lead::TYPE_INDIVIDUAL, 'individual' => Lead::TYPE_INDIVIDUAL,
    ];

    #[Route('', name: 'app_lead_import_file', methods: ['GET', 'POST'])]
    public function import(
        Request $request,
        LeadRepository $repo,
        LeadCategoryRepository $categoryRepo,
        SpreadsheetRowReader $reader,
        ValidatorInterface $validator,
    ): Response {
        if (!$request->isMethod('POST')) {
            return $this->render('lead/import_file.html.twig');
        }

        $this->denyUnlessCsrf('lead_import_file', $request);
        try {
            $rows = $reader->read($request->files->get('file'));
        } catch (ImportException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->render('lead/import_file.html.twig');
        }

        $analysis = $this->analyse($rows, $repo, $categoryRepo, $validator);
        $request->getSession()->set(self::SESSION_KEY, $analysis);

        return $this->render('lead/import_preview.html.twig', $analysis);
    }

    #[Route('/confirmer', name: 'app_lead_import_confirm', methods: ['POST'])]
    public function confirm(
        Request $request,
        EntityManagerInterface $em,
        LeadRepository $repo,
        LeadCategoryRepository $categoryRepo,
        ScoringService $scoring,
        ActivityLogService $logger,
        ValidatorInterface $validator,
    ): Response {
        $this->denyUnlessCsrf('lead_import_confirm', $request);
        $analysis = $request->getSession()->get(self::SESSION_KEY);
        if (!is_array($analysis) || !isset($analysis['toImport'])) {
            $this->addFlash('error', 'Aucun import en attente : chargez à nouveau le fichier.');

            return $this->redirectToRoute('app_lead_import_file');
        }

        // Nouvelle vérification : un prospect a pu être créé entre l'aperçu et la confirmation.
        $this->doublons->oublier();
        $imported = 0;
        $skipped = 0;
        $vus = [];
        foreach ($analysis['toImport'] as $row) {
            if ($this->doublonSur($row, $vus)) {
                ++$skipped;
                continue;
            }
            $lead = $this->buildLead($row, $categoryRepo);
            if (count($validator->validate($lead)) > 0) {
                ++$skipped;
                continue;
            }
            $lead->setScore($scoring->calculate($lead));
            $em->persist($lead);
            ++$imported;
        }
        $em->flush();

        $request->getSession()->set(self::SESSION_KEY, ['rejected' => $analysis['rejected']]);
        $summary = sprintf('%d prospect(s) importé(s), %d doublon(s) ignoré(s), %d ligne(s) rejetée(s).', $imported, count($analysis['duplicates']) + $skipped, count($analysis['rejected']));
        if ([] !== ($analysis['possibles'] ?? [])) {
            $summary .= sprintf(' %d nom(s) proche(s) d’un prospect existant, à vérifier.', count($analysis['possibles']));
        }
        $logger->log('Import fichier', $summary);
        $this->addFlash('success', $summary);

        return $this->redirectToRoute('app_leads');
    }

    #[Route('/rapport.csv', name: 'app_lead_import_report', methods: ['GET'])]
    public function report(Request $request): Response
    {
        $rejected = $request->getSession()->get(self::SESSION_KEY)['rejected'] ?? [];
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // BOM : accents lisibles dans Excel
        fputcsv($out, ['Ligne', 'Entreprise', 'Raison'], ';', '"', '');
        foreach ($rejected as $r) {
            // Neutralise les formules (=, +, -, @) à l'ouverture dans un tableur.
            $cells = array_map(fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v, [$r['line'], $r['name'], $r['reason']]);
            fputcsv($out, $cells, ';', '"', '');
        }
        rewind($out);

        return new Response((string) stream_get_contents($out), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="import-prospects-lignes-rejetees.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @param list<array<string, string>> $rows
     *
     * @return array{toImport: list<array<string, mixed>>, duplicates: list<array{line: int, name: string}>, rejected: list<array{line: int, name: string, reason: string}>}
     */
    private function analyse(array $rows, LeadRepository $repo, LeadCategoryRepository $categoryRepo, ValidatorInterface $validator): array
    {
        $vus = [];
        $result = ['toImport' => [], 'duplicates' => [], 'rejected' => [], 'possibles' => []];

        foreach ($rows as $index => $data) {
            $line = $index + 2; // +1 pour l'en-tête, +1 car les tableurs commencent à 1
            $name = trim($data['entreprise'] ?? $data['nom'] ?? $data['companyname'] ?? '');
            if ('' === $name) {
                $result['rejected'][] = ['line' => $line, 'name' => '', 'reason' => 'Nom d\'entreprise manquant'];
                continue;
            }

            $typeLabel = mb_strtolower(trim($data['type'] ?? ''));
            if ('' !== $typeLabel && !isset(self::TYPES[$typeLabel])) {
                $result['rejected'][] = ['line' => $line, 'name' => $name, 'reason' => sprintf('Type « %s » inconnu (professionnel ou particulier)', $typeLabel)];
                continue;
            }
            $categoryName = trim($data['categorie'] ?? $data['category'] ?? '');
            if ('' !== $categoryName && null === $categoryRepo->findOneBy(['name' => $categoryName])) {
                $result['rejected'][] = ['line' => $line, 'name' => $name, 'reason' => sprintf('Catégorie « %s » inconnue', $categoryName)];
                continue;
            }

            $row = [
                'line' => $line,
                'companyName' => $name,
                'city' => trim($data['ville'] ?? $data['city'] ?? ''),
                'email' => trim($data['email'] ?? '') ?: null,
                'phone' => trim($data['telephone'] ?? $data['phone'] ?? '') ?: null,
                'category' => '' === $categoryName ? null : $categoryName,
                'type' => '' === $typeLabel ? Lead::TYPE_UNKNOWN : self::TYPES[$typeLabel],
            ];
            $violations = $validator->validate($this->buildLead($row, $categoryRepo));
            if (count($violations) > 0) {
                $reasons = [];
                foreach ($violations as $v) {
                    $reasons[] = $v->getPropertyPath().' : '.$v->getMessage();
                }
                $result['rejected'][] = ['line' => $line, 'name' => $name, 'reason' => implode(' ; ', $reasons)];
                continue;
            }

            // SUITE B4 : doublon sûr (même nom nettoyé, e-mail ou téléphone, en base ou plus haut dans le fichier) : ignoré.
            // Nom seulement proche : importé, et signalé pour vérification.
            if ($this->doublonSur($row, $vus)) {
                $result['duplicates'][] = ['line' => $line, 'name' => $name];
                continue;
            }
            foreach ($this->doublons->chercher(['nom' => $name]) as $d) {
                if (Doublons::POSSIBLE === $d['niveau']) {
                    $result['possibles'][] = ['line' => $line, 'name' => $name, 'existant' => $d['nom']];
                    break;
                }
            }
            $result['toImport'][] = $row;
        }

        return $result;
    }

    private function buildLead(array $row, LeadCategoryRepository $categoryRepo): Lead
    {
        $lead = new Lead();
        $lead->setCompanyName($row['companyName']);
        $lead->setCity($row['city']);
        $lead->setEmail($row['email']);
        $lead->setPhone($row['phone']);
        $lead->setProspectType($row['type']);
        $lead->setSource('Import Excel');
        if (null !== $row['category']) {
            $lead->setCategory($categoryRepo->findOneBy(['name' => $row['category']]));
        }

        return $lead;
    }

    /** @return array<string, true> */
    /**
     * @param array<string, mixed> $row
     * @param array<string, true>  $vus clés déjà vues dans le fichier
     */
    private function doublonSur(array $row, array &$vus): bool
    {
        $cles = array_filter(['n:'.Doublons::cleNom((string) $row['companyName']), 'e:'.Doublons::email($row['email'] ?? null), 't:'.Doublons::telephone($row['phone'] ?? null)],
            static fn (string $k) => strlen($k) > 2);
        $sur = [] !== array_intersect_key($vus, array_flip($cles));
        foreach ($this->doublons->chercher(['nom' => $row['companyName'], 'email' => $row['email'] ?? null, 'telephone' => $row['phone'] ?? null]) as $d) {
            $sur = $sur || Doublons::SUR === $d['niveau'];
        }
        foreach ($cles as $k) {
            $vus[$k] = true;
        }

        return $sur;
    }
}
