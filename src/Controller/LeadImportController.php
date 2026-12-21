<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Repository\LeadCategoryRepository;
use App\Repository\LeadRepository;
use App\Service\ActivityLogService;
use App\Service\ScoringService;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Import\ImportException;
use App\Service\Import\SpreadsheetRowReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/acquisition/import-file')]
#[IsGranted('ROLE_ADMIN')]
class LeadImportController extends AbstractController
{
    use CsrfGuardTrait;

    #[Route('', name: 'app_lead_import_file', methods: ['GET', 'POST'])]
    public function import(
        Request $request,
        EntityManagerInterface $em,
        LeadRepository $repo,
        LeadCategoryRepository $categoryRepo,
        ScoringService $scoring,
        ActivityLogService $logger,
        SpreadsheetRowReader $reader,
        ValidatorInterface $validator,
    ): Response {
        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('lead_import_file', $request);
            try {
                $rows = $reader->read($request->files->get('file'));
            } catch (ImportException $e) {
                $this->addFlash('error', $e->getMessage());

                return $this->render('lead/import_file.html.twig');
            }

            $existingNames = [];
            foreach ($repo->createQueryBuilder('l')->select('l.companyName')->getQuery()->getSingleColumnResult() as $existing) {
                $existingNames[mb_strtolower(trim((string) $existing))] = true;
            }

            $imported = 0;
            $skipped = 0;
            $rejected = [];

            foreach ($rows as $index => $data) {
                $line = $index + 2; // +1 pour l'en-tête, +1 car les tableurs commencent à 1
                $name = $data['entreprise'] ?? $data['nom'] ?? $data['companyname'] ?? '';
                if ('' === $name) {
                    $rejected[] = sprintf('ligne %d : nom d\'entreprise manquant', $line);
                    continue;
                }

                $normalized = mb_strtolower($name);
                if (isset($existingNames[$normalized])) {
                    ++$skipped;
                    continue;
                }

                $lead = new Lead();
                $lead->setCompanyName($name);
                $lead->setCity($data['ville'] ?? $data['city'] ?? '');
                $lead->setEmail(($data['email'] ?? '') ?: null);
                $lead->setPhone(($data['telephone'] ?? $data['phone'] ?? '') ?: null);
                $lead->setSource('Import Excel');

                $categoryName = $data['categorie'] ?? $data['category'] ?? '';
                if ('' !== $categoryName) {
                    $lead->setCategory($categoryRepo->findOneBy(['name' => $categoryName]));
                }

                $violations = $validator->validate($lead);
                if (count($violations) > 0) {
                    $v = $violations[0];
                    $rejected[] = sprintf('ligne %d : %s (%s)', $line, $v->getMessage(), $v->getPropertyPath());
                    continue;
                }

                $lead->setScore($scoring->calculate($lead));
                $em->persist($lead);
                $existingNames[$normalized] = true;
                ++$imported;
            }

            $em->flush();
            $logger->log('Import fichier', sprintf('%d prospects importés, %d doublons ignorés, %d lignes rejetées', $imported, $skipped, count($rejected)));
            $this->addFlash('success', sprintf('%d prospect(s) importé(s), %d doublon(s) ignoré(s), %d ligne(s) rejetée(s).', $imported, $skipped, count($rejected)));
            if ([] !== $rejected) {
                $this->addFlash('error', 'Lignes rejetées : '.implode(' ; ', array_slice($rejected, 0, 20)).(count($rejected) > 20 ? ' ; …' : ''));
            }

            return $this->redirectToRoute('app_leads');
        }

        return $this->render('lead/import_file.html.twig');
    }
}