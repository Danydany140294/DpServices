<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\MissionListQuery;
use Knp\Component\Pager\Pagination\PaginationInterface;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Session 3, point 12 : liste de demandes ordonnée en base, onglets, et mise en
 * évidence de la demande qu'on vient de créer ou de modifier (on arrive sur sa page).
 */
trait MissionListTrait
{
    private const LIST_PER_PAGE = 10;
    private const HIGHLIGHT_KEY = 'list_highlight';
    private const LIST_STATE_KEY = 'list_state';

    /** À appeler après une création ou une modification : la liste montrera cette demande. */
    private function rememberHighlight(Request $request, ?int $id): void
    {
        if (null !== $id && $request->hasSession()) {
            $request->getSession()->set(self::HIGHLIGHT_KEY, $id);
        }
    }

    /**
     * Session 3, point 17 : retour à la liste dans l'état où on l'a laissée (onglet,
     * filtres, page). L'état vient du champ caché « _back » (ou du dernier état
     * de la session) ; seuls les paramètres connus de la liste sont repris, la route est
     * fixée par le code : pas de redirection vers un autre site possible.
     */
    private function backToList(Request $request, string $route, bool $recomputePage = false): RedirectResponse
    {
        // LOT 4 : action lancée depuis la fenêtre du calendrier : retour au même jour du calendrier.
        if ('calendrier' === $request->request->getString('_retour')) {
            $date = $request->request->getString('_date');

            return $this->redirectToRoute('app_calendar', 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? ['date' => $date] : []);
        }
        $params = self::listBackParams($request);
        if ($recomputePage) {
            unset($params['page']);
        }

        return $this->redirectToRoute($route, $params);
    }

    /** @return array<string, string> */
    private static function listBackParams(Request $request): array
    {
        // Formulaire de la liste : champ caché « _back ». Pages de formulaire
        // (valider, heures, modifier) : dernier état de la liste vu dans la session.
        $raw = $request->request->getString('_back');
        if ('' === $raw && $request->hasSession()) {
            $saved = $request->getSession()->get(self::LIST_STATE_KEY);
            $raw = is_string($saved) ? $saved : '';
        }
        parse_str(mb_substr($raw, 0, 500), $query);
        $out = [];
        foreach (MissionListQuery::KEPT_PARAMS as $key) {
            $value = $query[$key] ?? null;
            if (is_scalar($value) && '' !== (string) $value && mb_strlen((string) $value) <= 40) {
                $out[$key] = (string) $value;
            }
        }
        // État par défaut (« Toutes », page 1) : adresse simple.
        if (MissionListQuery::TAB_ALL === ($out['tab'] ?? null)) {
            unset($out['tab']);
        }
        if ('1' === ($out['page'] ?? null)) {
            unset($out['page']);
        }

        return $out;
    }

    /**
     * @return array{requests: PaginationInterface, tab: string, tabs: array<string, string>, counts: array<string, int>, highlight: ?int, listParams: array<string, mixed>, listBack: string}
     */
    private function missionList(Request $request, MissionListQuery $lists, PaginatorInterface $paginator, array $filters, ?User $owner = null): array
    {
        $tab = MissionListQuery::normalizeTab($request->query->getString('tab'));
        $page = $request->query->getInt('page', 0);
        $highlight = $request->hasSession() ? $request->getSession()->remove(self::HIGHLIGHT_KEY) : null;
        $highlight = is_int($highlight) ? $highlight : null;
        // Session 3, point 29 : ?focus=ID (lien depuis l'historique) met une mission en évidence, à la bonne page.
        if (null === $highlight && $request->query->getInt('focus') > 0) {
            $highlight = $request->query->getInt('focus');
        }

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
        $params = array_filter(array_intersect_key($request->query->all(), array_flip(MissionListQuery::KEPT_PARAMS)), fn ($v) => '' !== $v);
        $params['tab'] = $tab;
        $listBack = http_build_query($params + ['page' => $requests->getCurrentPageNumber()]);
        if ($request->hasSession()) {
            $request->getSession()->set(self::LIST_STATE_KEY, $listBack);
        }

        return [
            'requests' => $requests,
            'tab' => $tab,
            'tabs' => MissionListQuery::TABS,
            'counts' => $lists->counts($filters, $owner),
            'highlight' => $highlight,
            'listParams' => $params,
            'listBack' => $listBack,
        ];
    }
}
