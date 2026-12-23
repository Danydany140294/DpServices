<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\MissionListQuery;
use Knp\Component\Pager\Pagination\PaginationInterface;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Session 3, point 12 : liste de demandes ordonnée en base, onglets, et mise en
 * évidence de la demande qu'on vient de créer ou de modifier (on arrive sur sa page).
 */
trait MissionListTrait
{
    private const LIST_PER_PAGE = 10;
    private const HIGHLIGHT_KEY = 'list_highlight';

    /** À appeler après une création ou une modification : la liste montrera cette demande. */
    private function rememberHighlight(Request $request, ?int $id): void
    {
        if (null !== $id && $request->hasSession()) {
            $request->getSession()->set(self::HIGHLIGHT_KEY, $id);
        }
    }

    /**
     * @return array{requests: PaginationInterface, tab: string, tabs: array<string, string>, counts: array<string, int>, highlight: ?int, listParams: array<string, mixed>}
     */
    private function missionList(Request $request, MissionListQuery $lists, PaginatorInterface $paginator, array $filters, ?User $owner = null): array
    {
        $tab = MissionListQuery::normalizeTab($request->query->getString('tab'));
        $page = $request->query->getInt('page', 0);
        $highlight = $request->hasSession() ? $request->getSession()->remove(self::HIGHLIGHT_KEY) : null;
        $highlight = is_int($highlight) ? $highlight : null;

        if (null !== $highlight && $page < 1) {
            $pos = $lists->positionOf($highlight, $tab, $filters, $owner);
            if (null === $pos && MissionListQuery::TAB_ALL !== $tab) {
                // Hors de l'onglet courant : on montre la demande dans « Toutes ».
                $tab = MissionListQuery::TAB_ALL;
                $pos = $lists->positionOf($highlight, $tab, $filters, $owner);
            }
            if (null !== $pos) {
                $page = intdiv($pos, self::LIST_PER_PAGE) + 1;
            }
        }

        $requests = $paginator->paginate($lists->builder($tab, $filters, $owner)->getQuery(), max(1, $page), self::LIST_PER_PAGE, [
            'distinct' => false,
            'sortFieldParameterName' => '_no_sort',
            'sortDirectionParameterName' => '_no_direction',
        ]);
        $params = array_filter(array_intersect_key($request->query->all(), array_flip(MissionListQuery::KEPT_PARAMS)), fn ($v) => null !== $v && '' !== $v);
        $params['tab'] = $tab;

        return [
            'requests' => $requests,
            'tab' => $tab,
            'tabs' => MissionListQuery::TABS,
            'counts' => $lists->counts($filters, $owner),
            'highlight' => $highlight,
            'listParams' => $params,
        ];
    }
}
