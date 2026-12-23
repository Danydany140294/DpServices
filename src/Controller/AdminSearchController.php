<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Entity\Property;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Session 3, point 20 : recherche de la barre du haut, pour l'administrateur
 * seulement (logements, demandes, utilisateurs). Lecture seule, 20 résultats
 * au plus par rubrique, jokers « % » et « _ » traités comme du texte.
 */
#[Route('/admin/search', name: 'app_admin_search', methods: ['GET'])]
#[IsGranted('ROLE_ADMIN')]
final class AdminSearchController extends AbstractController
{
    private const LIMIT = 20;

    public function __invoke(Request $request, EntityManagerInterface $em): Response
    {
        $q = trim(mb_substr($request->query->getString('q'), 0, 100));
        $results = ['properties' => [], 'requests' => [], 'users' => []];
        $tooShort = mb_strlen($q) < 2;

        if (!$tooShort) {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';

            $results['properties'] = $em->createQueryBuilder()->select('p')->from(Property::class, 'p')
                ->where('LOWER(p.name) LIKE :q OR LOWER(COALESCE(p.address, \'\')) LIKE :q')
                ->setParameter('q', $like)->orderBy('p.name', 'ASC')->addOrderBy('p.id', 'ASC')
                ->setMaxResults(self::LIMIT)->getQuery()->getResult();

            $results['users'] = $em->createQueryBuilder()->select('u')->from(User::class, 'u')
                ->where('LOWER(u.firstname) LIKE :q OR LOWER(u.lastname) LIKE :q OR LOWER(u.email) LIKE :q OR LOWER(CONCAT(u.firstname, \' \', u.lastname)) LIKE :q')
                ->setParameter('q', $like)->orderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC')->addOrderBy('u.id', 'ASC')
                ->setMaxResults(self::LIMIT)->getQuery()->getResult();

            $qb = $em->createQueryBuilder()->select('r', 'p')->from(CleaningRequest::class, 'r')->join('r.property', 'p')
                ->leftJoin('r.assignedCleaner', 'c')->leftJoin('p.owner', 'o')
                ->where('LOWER(p.name) LIKE :q OR LOWER(COALESCE(c.lastname, \'\')) LIKE :q OR LOWER(COALESCE(o.lastname, \'\')) LIKE :q')
                ->setParameter('q', $like);
            // « 24/12/2026 » : recherche aussi par date prévue.
            $date = \DateTimeImmutable::createFromFormat('!d/m/Y', $q);
            if ($date && $date->format('d/m/Y') === $q) {
                $qb->orWhere('r.scheduledDate = :d')->setParameter('d', $date, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE);
            }
            $results['requests'] = $qb->orderBy('r.scheduledDate', 'DESC')->addOrderBy('r.scheduledTime', 'DESC')->addOrderBy('r.id', 'DESC')
                ->setMaxResults(self::LIMIT)->getQuery()->getResult();
        }

        return $this->render('admin/search.html.twig', ['q' => $q, 'tooShort' => $tooShort, 'results' => $results, 'limit' => self::LIMIT]);
    }
}
