<?php

namespace App\Controller;

use App\Entity\ActivityLog;
use App\Entity\User;
use App\Repository\ActivityLogRepository;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/logs')]
#[IsGranted('ROLE_ADMIN')]
class ActivityLogController extends AbstractController
{
    /** Session 3, point 29 : 50 lignes par page (l'ancienne limite fixe de 100 lignes cachait le reste). */
    private const PER_PAGE = 50;

    #[Route('', name: 'app_logs')]
    public function index(Request $request, ActivityLogRepository $repo, PaginatorInterface $paginator): Response
    {
        // Filtres simples, tous facultatifs : jour, type d'action, personne.
        $date = $request->query->getString('date');
        $day = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        $action = mb_substr($request->query->getString('action'), 0, 120);
        $authorId = $request->query->getInt('author');

        $qb = $repo->createQueryBuilder('l')
            ->leftJoin('l.author', 'a')->addSelect('a')
            ->orderBy('l.createdAt', 'DESC')->addOrderBy('l.id', 'DESC');
        if (false !== $day) {
            $qb->andWhere('l.createdAt >= :from AND l.createdAt < :to')
                ->setParameter('from', $day)->setParameter('to', $day->modify('+1 day'));
        }
        if ('' !== $action) {
            $qb->andWhere('l.action = :action')->setParameter('action', $action);
        }
        if ($authorId > 0) {
            $qb->andWhere('a.id = :author')->setParameter('author', $authorId);
        }

        $logs = $paginator->paginate($qb->getQuery(), max(1, $request->query->getInt('page', 1)), self::PER_PAGE, [
            'distinct' => false,
            'sortFieldParameterName' => '_no_sort',
            'sortDirectionParameterName' => '_no_direction',
        ]);

        return $this->render('activity_log/index.html.twig', [
            'logs' => $logs,
            'actions' => array_column($repo->createQueryBuilder('l')->select('DISTINCT l.action')->orderBy('l.action')->getQuery()->getScalarResult(), 'action'),
            'authors' => $this->historyAuthors($repo),
            'filters' => ['date' => false !== $day ? $date : '', 'action' => $action, 'author' => $authorId > 0 ? $authorId : null],
        ]);
    }

    /** @return list<User> personnes ayant au moins une ligne d'historique */
    private function historyAuthors(ActivityLogRepository $repo): array
    {
        return $repo->getEntityManager()->createQueryBuilder()
            ->select('u')->from(User::class, 'u')
            ->where('u.id IN (SELECT IDENTITY(l2.author) FROM '.ActivityLog::class.' l2)')
            ->orderBy('u.lastname')->addOrderBy('u.firstname')
            ->getQuery()->getResult();
    }
}
