<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\ActivityLogService;
use App\Service\Company\CompanySettingsProvider;
use App\Service\EmailService;
use App\Service\Report\OwnerMonthlyReport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Session 4, point A1 : rapports mensuels des propriétaires. */
class ReportController extends AbstractController
{
    use CsrfGuardTrait;

    public function __construct(private readonly OwnerMonthlyReport $reports)
    {
    }

    #[Route('/admin/reports', name: 'app_admin_reports', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function admin(Request $request, UserRepository $users, CompanySettingsProvider $company): Response
    {
        $owners = $users->findByRole('ROLE_OWNER');
        $month = $request->query->getString('month', OwnerMonthlyReport::previousPeriod());
        $ownerId = $request->query->getInt('owner');
        $selected = null;
        foreach ($owners as $o) {
            if ($o->getId() === $ownerId) {
                $selected = $o;
            }
        }
        $report = null;
        if (null !== $selected && null !== OwnerMonthlyReport::parsePeriod($month)) {
            $report = $this->reports->build($selected, $month);
        }

        return $this->render('report/admin.html.twig', [
            'owners' => $owners,
            'selectedOwner' => $selected,
            'month' => null !== OwnerMonthlyReport::parsePeriod($month) ? $month : OwnerMonthlyReport::previousPeriod(),
            'maxMonth' => (new \DateTimeImmutable())->format('Y-m'),
            'report' => $report,
            'company' => $company->get(),
        ]);
    }

    #[Route('/admin/reports/{id}/{month}/pdf', name: 'app_admin_report_pdf', requirements: ['id' => '\d+', 'month' => '\d{4}-\d{2}'], methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminPdf(User $owner, string $month): Response
    {
        $this->assertOwnerAndPeriod($owner, $month);

        return $this->pdfResponse($owner, $month);
    }

    #[Route('/admin/reports/{id}/{month}/send', name: 'app_admin_report_send', requirements: ['id' => '\d+', 'month' => '\d{4}-\d{2}'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function send(User $owner, string $month, Request $request, EmailService $mail, ActivityLogService $journal): Response
    {
        $this->denyUnlessCsrf('report_send'.$owner->getId().$month, $request);
        $this->assertOwnerAndPeriod($owner, $month);
        try {
            $mail->sendOwnerMonthlyReport((string) $owner->getEmail(), (string) $owner->getFirstname(), OwnerMonthlyReport::label($month), $this->reports->pdf($owner, $month), OwnerMonthlyReport::filename($month));
            $journal->log('Rapport mensuel envoyé', sprintf('%s %s — %s', $owner->getFirstname(), $owner->getLastname(), OwnerMonthlyReport::label($month)), 'Utilisateur n° '.$owner->getId());
            $this->addFlash('success', sprintf('Rapport de %s envoyé à %s.', OwnerMonthlyReport::label($month), $owner->getEmail()));
        } catch (\Throwable) {
            $this->addFlash('error', 'Le rapport n\'a pas pu être envoyé (service d\'e-mail indisponible). Réessayez plus tard.');
        }

        return $this->redirectToRoute('app_admin_reports', ['owner' => $owner->getId(), 'month' => $month]);
    }

    #[Route('/owner/reports', name: 'app_owner_reports', methods: ['GET'])]
    #[IsGranted('ROLE_OWNER')]
    public function owner(EntityManagerInterface $em): Response
    {
        $owner = $this->getUser();
        \assert($owner instanceof User);
        $now = new \DateTimeImmutable('first day of this month');
        $from = $now->modify('-11 months');
        $rows = $em->createQueryBuilder()
            ->select('r.scheduledDate AS day, r.status AS status')
            ->from(CleaningRequest::class, 'r')->join('r.property', 'p')
            ->where('p.owner = :owner')->andWhere('r.scheduledDate >= :from')
            ->andWhere('r.status IN (:st)')
            ->setParameter('owner', $owner)->setParameter('from', $from)
            ->setParameter('st', [CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED])
            ->getQuery()->getArrayResult();
        $counts = [];
        foreach ($rows as $r) {
            $p = $r['day']->format('Y-m');
            $counts[$p][$r['status']] = ($counts[$p][$r['status']] ?? 0) + 1;
        }
        $months = [];
        for ($d = $now, $i = 0; $i < 12; ++$i, $d = $d->modify('-1 month')) {
            $p = $d->format('Y-m');
            $months[] = [
                'period' => $p,
                'label' => OwnerMonthlyReport::label($p),
                'current' => 0 === $i,
                'done' => $counts[$p][CleaningRequest::STATUS_COMPLETED] ?? 0,
                'cancelled' => $counts[$p][CleaningRequest::STATUS_CANCELLED] ?? 0,
            ];
        }

        return $this->render('report/owner.html.twig', ['months' => $months]);
    }

    /** Le propriétaire n'obtient que SES rapports : l'adresse ne contient aucun identifiant de propriétaire. */
    #[Route('/owner/reports/{month}/pdf', name: 'app_owner_report_pdf', requirements: ['month' => '\d{4}-\d{2}'], methods: ['GET'])]
    #[IsGranted('ROLE_OWNER')]
    public function ownerPdf(string $month): Response
    {
        $owner = $this->getUser();
        \assert($owner instanceof User);
        $this->assertOwnerAndPeriod($owner, $month);

        return $this->pdfResponse($owner, $month);
    }

    private function assertOwnerAndPeriod(User $owner, string $month): void
    {
        if (!in_array('ROLE_OWNER', $owner->getRoles(), true) || null === OwnerMonthlyReport::parsePeriod($month)) {
            throw $this->createNotFoundException();
        }
    }

    private function pdfResponse(User $owner, string $month): Response
    {
        $response = new Response($this->reports->pdf($owner, $month));
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, OwnerMonthlyReport::filename($month)));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
