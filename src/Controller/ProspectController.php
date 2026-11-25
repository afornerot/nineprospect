<?php

namespace App\Controller;

use App\Controller\Trait\CrudDeleteTrait;
use App\Controller\Trait\LayoutRenderTrait;
use App\Entity\PipelineEtape;
use App\Entity\Prospect;
use App\Entity\ProspectSprint;
use App\Entity\Sprint;
use App\Enum\PipelineStatut;
use App\Enum\QualificationProduit;
use App\Form\ProspectType;
use App\Http\ContexteRetour;
use App\Repository\ActionTypeDefautRepository;
use App\Repository\CibleRepository;
use App\Repository\ProduitRepository;
use App\Repository\DepartementRepository;
use App\Repository\PipelineRepository;
use App\Repository\ProspectProduitRepository;
use App\Repository\ProspectRepository;
use App\Repository\SprintRepository;
use App\Repository\UserRepository;
use App\Service\AdresseApi;
use App\Service\AnnuaireEntreprises;
use App\Service\DolibarrApi;
use App\Service\DolibarrDocumentsSync;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/user/prospects')]
class ProspectController extends AbstractController
{
    use CrudDeleteTrait;
    use LayoutRenderTrait;

    public function __construct(
        private ProspectRepository $prospects,
        private SprintRepository $sprints,
        private PipelineRepository $pipelines,
        private DepartementRepository $departements,
        private UserRepository $users,
        private EntityManagerInterface $em,
        private ProduitRepository $produits,
        private CibleRepository $cibles,
        private ProspectProduitRepository $prospectProduits,
        #[Autowire('%mapboxPublicToken%')]
        private string $mapboxPublicToken,
        private AnnuaireEntreprises $annuaire,
        private AdresseApi $adresseApi,
        private ActionTypeDefautRepository $types,
        private DolibarrApi $dolibarr,
        private DolibarrDocumentsSync $documentsSync,
    ) {
    }

    #[Route('', name: 'app_user_prospects')]
    public function list(Request $request): Response
    {
        $filtres = $this->lireFiltres($request);

        return $this->renderLayout('prospects/list.html.twig', 'Prospects', [
            'routesubmit' => 'app_user_prospects_submit',
            'routeupdate' => 'app_user_prospects_update',
            'routeshow' => 'app_user_prospects_show',
            'filtres' => $filtres,
            'sprints' => $this->sprints->findAllOrdered(),
            'utilisateurs' => $this->users->findAll(),
            'produits' => $this->produits->findAllOrdered(),
            'cibles' => $this->cibles->findAllOrdered(),
            'dolibarrActif' => $this->dolibarr->isConfigured(),
        ]);
    }

    /**
     * Endpoint DataTables server-side de la liste : filtres + tri + pagination
     * (bornés côté serveur), rendu HTML des lignes parsé en cellules JSON.
     * Le tri repose sur des clés calculées (nom, contact, téléphone, vague,
     * pipeline) voir ProspectRepository::idsTries().
     */
    #[Route('/data', name: 'app_user_prospects_data')]
    public function data(Request $request): JsonResponse
    {
        $filtres = $this->lireFiltres($request);

        // Recherche globale du contrôle DataTables : même sémantique que « q ».
        $rechercheGlobale = trim((string) ($request->query->all('search')['value'] ?? ''));
        if ('' !== $rechercheGlobale) {
            $filtres['recherche'] = $rechercheGlobale;
        }

        $ordre = $request->query->all('order')[0] ?? [];
        $colonne = max(0, min(5, (int) ($ordre['column'] ?? 1)));
        $direction = 'desc' === strtolower((string) ($ordre['dir'] ?? 'asc')) ? 'desc' : 'asc';
        $start = max(0, (int) $request->query->get('start', 0));
        // « length » = taille de page ; -1 (« Tous ») borné à 1000.
        $longueur = min(1000, max(1, (int) $request->query->get('length', 100)));

        $ids = $this->prospects->idsTries($filtres, $colonne, $direction);
        $prospects = $this->prospects->trouverParIds(array_slice($ids, $start, $longueur));

        $html = $this->renderView('prospects/_lignes.html.twig', [
            'prospects' => $prospects,
            'routeshow' => 'app_user_prospects_show',
            'routeupdate' => 'app_user_prospects_update',
            'produits' => $this->produits->findAllOrdered(),
        ]);

        // Découpe du HTML rendu : un objet par ligne {DT_RowId, 0..n-1 td},
        // clé numérique = index de colonne (lu par DataTables côté client).
        $lignes = [];
        if (preg_match_all('/<tr id="prospect-(\d+)">(.*?)<\/tr>/s', $html, $correspondances, PREG_SET_ORDER)) {
            foreach ($correspondances as $correspondance) {
                preg_match_all('/<td[^>]*>(.*?)<\/td>/s', $correspondance[2], $cellules);
                $ligne = ['DT_RowId' => 'prospect-'.$correspondance[1]];
                foreach ($cellules[1] as $index => $cellule) {
                    $ligne[$index] = $cellule;
                }
                $lignes[] = $ligne;
            }
        }

        // Repositionnement : index du prospect ciblé (fragment #prospect-N,
        // transmis par le JS via « positionner » — sans collision avec le
        // filtre « cible ») dans la liste TRIÉE ET FILTRÉE, null si absent
        // du filtrage courant.
        $positionner = $this->paramEntier($request, 'positionner');
        $indexCible = null;
        if (null !== $positionner) {
            $position = array_search($positionner, $ids, true);
            if (false !== $position) {
                $indexCible = (int) $position;
            }
        }

        return $this->json([
            'draw' => (int) $request->query->get('draw', 0),
            'recordsTotal' => $this->prospects->compterTotal(),
            'recordsFiltered' => count($ids),
            'data' => $lignes,
            'cibleIndex' => $indexCible,
        ]);
    }

    #[Route('/show/{id}', name: 'app_user_prospects_show')]
    public function show(int $id, Request $request): Response
    {
        $prospect = $this->prospects->find($id);
        if (!$prospect) {
            $this->addFlash('error', 'Prospect introuvable.');

            return $this->redirectToRoute('app_user_prospects');
        }

        $vagueCourante = $prospect->vagueCourante();
        $prevNext = null;
        if (null !== $vagueCourante && null !== $vagueCourante->getSprint()) {
            $prevNext = $this->prospects->findPrevNextInSprint($id, $vagueCourante->getSprint()->getId());
        }

        // « Retour à la liste » = URL nue de la liste ; les écrans de saisie
        // ouverts depuis cette fiche reviennent sur la fiche.
        // Documents Dolibarr : rafraîchis à l'ouverture de la fiche (synchro
        // en base), puis lus depuis nineprospect — l'association à un produit
        // vit ici et survit aux allers-retours Dolibarr.
        $erreurDocuments = null !== $prospect->getIdDolibarr()
            ? $this->documentsSync->synchroniser($prospect)
            : null;

        // Devis / commandes mémorisés en base (synchro Dolibarr + saisies
        // manuelles), groupés par type.
        $documentsGroupes = $this->em->getRepository(\App\Entity\ProspectDocument::class)->parProspect($prospect);

        return $this->renderLayout('prospects/show.html.twig', $prospect->getNom() ?? 'Prospect', [
            'prospect' => $prospect,
            'routeupdate' => 'app_user_prospects_update',
            'mapboxToken' => $this->mapboxPublicToken,
            'typesSuggestions' => $this->types->findActifsOrdonnes(),
            'prevNext' => $prevNext,
            // Tiers Dolibarr lié : null si non lié ou intégration muette.
            'tiers' => $this->dolibarr->findById((string) $prospect->getIdDolibarr()),
            'tiersUrl' => $this->dolibarr->cardUrl($prospect->getIdDolibarr()),
            'dolibarrActif' => $this->dolibarr->isConfigured(),
            'documents' => $documentsGroupes,
            'erreurDocuments' => $erreurDocuments,
            // Produits proposables à l'association d'un document.
            'produits' => $this->produits->findAllOrdered(),
            // Vagues auxquelles le prospect n'appartient pas encore (bouton
            // « Ajouter à une vague » de la fiche).
            'vaguesDisponibles' => array_filter(
                $this->sprints->findAllOrdered(),
                fn (Sprint $sprint): bool => null === $prospect->lienPour($sprint),
            ),
            // « Retour à la liste » : URL nue de la liste. La sélection
            // (filtres, tri, page) est replacée côté client depuis
            // localStorage (voir app.js), l'ancre repositionne sur la ligne.
            'listeUrl' => $this->generateUrl('app_user_prospects').'#prospect-'.$id,
        ]);
    }

    /**
     * GET /user/prospects/verify/{id}
     * Interroge l'API Annuaire des Entreprises sur la base du nom + CP
     * du prospect, et retourne une modale Bootstrap avec la liste (toujours)
     * des résultats trouvés. L'utilisateur choisit ensuite lequel appliquer.
     *
     * Le contenu retourné est un fragment HTML destiné à être inséré dans
     * la fiche prospect (pas une page entière).
     */
    #[Route('/verify/{id}', name: 'app_user_prospects_verify', methods: ['GET'])]
    public function verify(int $id, Request $request): Response
    {
        $prospect = $this->prospects->find($id);
        if (!$prospect) {
            return new Response('Prospect introuvable.', 404);
        }

        // Critère de recherche : priorité au query param `q` (saisi
        // directement dans la modale). Aucun filtre auto par code postal :
        // le critère est utilisé tel quel.
        $q = trim((string) $request->query->get('q', ''));
        if ('' === $q) {
            $q = (string) ($prospect->getNom() ?? '');
        }
        $response = '' === $q ? ['results' => [], 'error' => null] : $this->annuaire->search($q);

        $rows = [];
        foreach ($response['results'] as $raw) {
            $rows[] = $this->annuaire->normalize($raw) + ['raw' => $raw];
        }

        $csrf = $this->container->get('security.csrf.token_manager')
            ->getToken('verify-prospect'.$id)->getValue();

        return $this->render('prospects/_verify_modal.html.twig', [
            'prospect' => $prospect,
            'rows' => $rows,
            'apiError' => $response['error'],
            'csrf' => $csrf,
            'applyUrl' => $this->generateUrl('app_user_prospects_verify_apply', ['id' => $id]),
            'searchUrl' => $this->generateUrl('app_user_prospects_verify', ['id' => $id]),
            'query' => $q,
        ]);
    }

    /**
     * POST /user/prospects/verify/{id}/apply
     * Applique les données de l'entreprise sélectionnée au prospect :
     *  - SIREN, SIRET, NAF, adresse, CP, ville, pays = FR
     *  - rcsRm + numTva calculés localement
     *  - latitude/longitude : depuis l'API si présents, sinon re-géocodage
     *
     * Réponse JSON :
     *   {ok, redirect} en cas de succès
     *   {ok:false, error} en cas d'erreur (CSRF, prospect introuvable, SIREN invalide)
     */
    #[Route('/verify/{id}/apply', name: 'app_user_prospects_verify_apply', methods: ['POST'])]
    public function verifyApply(int $id, Request $request): JsonResponse
    {
        $prospect = $this->prospects->find($id);
        if (!$prospect) {
            return new JsonResponse(['ok' => false, 'error' => 'Prospect introuvable.'], 404);
        }

        $body = json_decode((string) $request->getContent(), true);
        if (!\is_array($body)) {
            return new JsonResponse(['ok' => false, 'error' => 'Body JSON invalide.'], 400);
        }

        $csrf = (string) ($body['csrf_token'] ?? '');
        if (!$this->isCsrfTokenValid('verify-prospect'.$id, $csrf)) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $siren = (string) preg_replace('/\D+/', '', (string) ($body['siren'] ?? ''));
        if (9 !== \strlen($siren)) {
            return new JsonResponse(['ok' => false, 'error' => 'SIREN invalide.'], 422);
        }

        // Re-cherche par SIREN exact côté serveur (jamais de confiance
        // aveugle au payload client).
        $row = $this->annuaire->searchBySiren($siren);
        if (null === $row) {
            return new JsonResponse(['ok' => false, 'error' => 'SIREN introuvable côté API.'], 422);
        }

        $this->applyAnnuaire($prospect, $row);
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'redirect' => $this->generateUrl('app_user_prospects_show', ['id' => $id]),
        ]);
    }

    /**
     * GET /user/prospects/{prospectId}/dolibarr/search?q=…
     * Recherche de tiers Dolibarr (lecture seule) pour la modale de liaison.
     * Renvoie un fragment HTML injecté dans la fiche prospect.
     */
    #[Route('/{prospectId}/dolibarr/search', name: 'app_user_prospects_dolibarr_search', methods: ['GET'])]
    public function dolibarrSearch(int $prospectId, Request $request): Response
    {
        $prospect = $this->prospects->find($prospectId);
        if (!$prospect) {
            return new Response('Prospect introuvable.', 404);
        }

        // Critère : `q` explicite, sinon le nom du prospect (recherche
        // pré-remplie à l'ouverture, comme la modale Annuaire).
        $q = trim((string) $request->query->get('q', ''));
        if ('' === $q) {
            $q = trim((string) $prospect->getNom());
        }

        $rows = [];
        $apiError = null;
        if ('' !== $q) {
            $response = $this->dolibarr->search($q);
            $apiError = $response['error'];
            foreach ($response['results'] as $raw) {
                $rows[] = $this->dolibarr->normalize($raw);
            }
        }

        return $this->render('prospects/_dolibarr_modal.html.twig', [
            'prospect' => $prospect,
            'query' => $q,
            'rows' => $rows,
            'apiError' => $apiError,
            'actif' => $this->dolibarr->isConfigured(),
            'csrf' => $this->container->get('security.csrf.token_manager')
                ->getToken('dolibarr-prospect')->getValue(),
            'searchUrl' => $this->generateUrl('app_user_prospects_dolibarr_search', ['prospectId' => $prospectId]),
            'linkUrl' => $this->generateUrl('app_user_prospects_dolibarr_link'),
        ]);
    }

    /**
     * POST /user/prospects/dolibarr/link
     * Lie un prospect à un tiers Dolibarr (`prospect.id_dolibarr`).
     * Body JSON : {prospectId, thirdpartyId, csrf_token}. Un `thirdpartyId`
     * vide retire la liaison.
     */
    #[Route('/dolibarr/link', name: 'app_user_prospects_dolibarr_link', methods: ['POST'])]
    public function dolibarrLink(Request $request): JsonResponse
    {
        $body = json_decode((string) $request->getContent(), true);
        if (!\is_array($body)) {
            return new JsonResponse(['ok' => false, 'error' => 'Body JSON invalide.'], 400);
        }

        if (!$this->isCsrfTokenValid('dolibarr-prospect', (string) ($body['csrf_token'] ?? ''))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $prospectId = (int) ($body['prospectId'] ?? 0);
        $prospect = $this->prospects->find($prospectId);
        if (!$prospect) {
            return new JsonResponse(['ok' => false, 'error' => 'Prospect introuvable.'], 404);
        }

        $thirdpartyId = trim((string) ($body['thirdpartyId'] ?? ''));

        if ('' === $thirdpartyId) {
            $prospect->setIdDolibarr(null);
            // Les documents mémorisés ne correspondent plus à une source
            // vivante : retirés immédiatement (sinon ils bloquent la
            // re-synchronisation du tiers vers un autre prospect via la
            // contrainte d'unicité type + id Dolibarr).
            $this->em->getRepository(\App\Entity\ProspectDocument::class)
                ->supprimerParProspect($prospect);
            $this->em->flush();

            return new JsonResponse(['ok' => true, 'thirdpartyId' => null]);
        }

        // Le tiers est revalidé côté serveur : on n'écrit jamais un ID fourni
        // par le client sans vérifier qu'il existe dans Dolibarr.
        $tiers = $this->dolibarr->findById($thirdpartyId);
        if (null === $tiers) {
            return new JsonResponse(['ok' => false, 'error' => 'Tiers Dolibarr introuvable.'], 422);
        }

        // Un tiers Dolibarr ne peut être lié qu'à un seul prospect.
        $dejaLien = $this->prospects->findOneBy(['idDolibarr' => (string) $tiers['id']]);
        if (null !== $dejaLien && $dejaLien->getId() !== $prospect->getId()) {
            $existingId = $dejaLien->getId();

            return new JsonResponse([
                'ok' => false,
                'error' => sprintf('Ce tiers Dolibarr est déjà lié au prospect id %d.', $existingId ?? 0),
                'existingId' => $existingId,
                'existingRedirect' => $existingId ? $this->generateUrl('app_user_prospects_show', ['id' => $existingId]) : null,
            ], 409);
        }

        $prospect->setIdDolibarr((string) $tiers['id']);
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'thirdpartyId' => $tiers['id'],
            'nom' => $tiers['nom'],
            'url' => $this->dolibarr->cardUrl((string) $tiers['id']),
        ]);
    }

    /**
     * Page « Créer un prospect depuis l'Annuaire des Entreprises ».
     * Permet de chercher une entreprise par nom/SIREN, et de générer un
     * nouveau prospect avec ses données (sans modifier un prospect existant).
     */
    #[Route('/from-annuaire', name: 'app_user_prospects_from_annuaire', methods: ['GET'])]
    public function fromAnnuaire(Request $request): Response
    {
        $q = trim((string) $request->query->get('q', ''));
        $rows = [];
        $apiError = null;
        if ('' !== $q) {
            $response = $this->annuaire->search($q);
            $apiError = $response['error'];
            foreach ($response['results'] as $raw) {
                $rows[] = $this->annuaire->normalize($raw) + ['raw' => $raw];
            }
        }

        $csrf = $this->container->get('security.csrf.token_manager')
            ->getToken('from-annuaire-create')->getValue();

        return $this->renderLayout('prospects/from_annuaire.html.twig', 'Créer un prospect depuis l\'Annuaire des Entreprises', [
            'query' => $q,
            'rows' => $rows,
            'apiError' => $apiError,
            'csrf' => $csrf,
            'createUrl' => $this->generateUrl('app_user_prospects_from_annuaire_create'),
            'routeList' => 'app_user_prospects',
        ]);
    }

    /**
     * Crée un nouveau prospect à partir d'un résultat de l'Annuaire des
     * Entreprises (depuis la page dédiée /user/prospects/from-annuaire).
     * Body JSON : {siren, csrf_token}.
     *
     * Réponse JSON : {ok, redirect} vers la fiche update du nouveau prospect.
     */
    #[Route('/from-annuaire/create', name: 'app_user_prospects_from_annuaire_create', methods: ['POST'])]
    public function fromAnnuaireCreate(Request $request): JsonResponse
    {
        $body = json_decode((string) $request->getContent(), true);
        if (!\is_array($body)) {
            return new JsonResponse(['ok' => false, 'error' => 'Body JSON invalide.'], 400);
        }

        $csrf = (string) ($body['csrf_token'] ?? '');
        if (!$this->isCsrfTokenValid('from-annuaire-create', $csrf)) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $siren = (string) preg_replace('/\D+/', '', (string) ($body['siren'] ?? ''));
        if (9 !== \strlen($siren)) {
            return new JsonResponse(['ok' => false, 'error' => 'SIREN invalide.'], 422);
        }

        $row = $this->annuaire->searchBySiren($siren);
        if (null === $row) {
            return new JsonResponse(['ok' => false, 'error' => 'SIREN introuvable côté API.'], 422);
        }

        // Refuse la création si un prospect a déjà ce SIREN.
        $existant = $this->prospects->findOneBy(['siren' => $siren]);
        if (null !== $existant) {
            $existingId = $existant->getId();

            return new JsonResponse([
                'ok' => false,
                'error' => sprintf('Un prospect existe déjà avec ce SIREN (id %d).', $existingId ?? 0),
                'existingId' => $existingId,
                'existingRedirect' => $existingId ? $this->generateUrl('app_user_prospects_show', ['id' => $existingId]) : null,
            ], 409);
        }

        $prospect = new Prospect();
        $prospect->setNom((string) ($this->annuaire->normalize($row)['nom'] ?? ''));
        $prospect->setCleEntreprise('annuaire:'.$siren.':'.uniqid());
        $this->applyAnnuaire($prospect, $row);
        $this->em->persist($prospect);
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'redirect' => $this->generateUrl('app_user_prospects_update', ['id' => $prospect->getId()]),
        ]);
    }

    /**
     * Page « Créer un prospect depuis Dolibarr ». Recherche de tiers
     * Dolibarr ; le prospect créé est pré-rempli avec les données du tiers
     * et déjà lié (`idDolibarr`). Un tiers déjà lié à un prospect est
     * désactivé dans les résultats : un tiers ne peut correspondre qu'à un
     * seul prospect.
     */
    #[Route('/from-dolibarr', name: 'app_user_prospects_from_dolibarr', methods: ['GET'])]
    public function fromDolibarr(Request $request): Response
    {
        $q = trim((string) $request->query->get('q', ''));
        $rows = [];
        $apiError = null;
        if ('' !== $q) {
            $response = $this->dolibarr->search($q);
            $apiError = $response['error'];
            foreach ($response['results'] as $raw) {
                $rows[] = $this->dolibarr->normalize($raw);
            }
        }

        // Tiers déjà liés : le bouton de création est désactivé pour eux.
        $lies = [];
        if ([] !== $rows) {
            foreach ($this->prospects->createQueryBuilder('p')
                ->select('p.id, p.idDolibarr')
                ->where('p.idDolibarr IS NOT NULL')
                ->getQuery()
                ->getArrayResult() as $lien) {
                $lies[(string) $lien['idDolibarr']] = (int) $lien['id'];
            }
            foreach ($rows as &$row) {
                $row['existingId'] = $lies[$row['id']] ?? null;
            }
            unset($row);
        }

        $csrf = $this->container->get('security.csrf.token_manager')
            ->getToken('from-dolibarr-create')->getValue();

        return $this->renderLayout('prospects/from_dolibarr.html.twig', 'Créer un prospect depuis Dolibarr', [
            'query' => $q,
            'rows' => $rows,
            'apiError' => $apiError,
            'actif' => $this->dolibarr->isConfigured(),
            'csrf' => $csrf,
            'createUrl' => $this->generateUrl('app_user_prospects_from_dolibarr_create'),
            'routeList' => 'app_user_prospects',
        ]);
    }

    /**
     * Crée un nouveau prospect à partir d'un tiers Dolibarr (page dédiée
     * /user/prospects/from-dolibarr). Body JSON : {thirdpartyId, csrf_token}.
     *
     * Refuse si le tiers est déjà lié à un prospect (unicité tiers ↔ prospect).
     * Réponse JSON : {ok, redirect} vers la fiche update du nouveau prospect.
     */
    #[Route('/from-dolibarr/create', name: 'app_user_prospects_from_dolibarr_create', methods: ['POST'])]
    public function fromDolibarrCreate(Request $request): JsonResponse
    {
        $body = json_decode((string) $request->getContent(), true);
        if (!\is_array($body)) {
            return new JsonResponse(['ok' => false, 'error' => 'Body JSON invalide.'], 400);
        }

        if (!$this->isCsrfTokenValid('from-dolibarr-create', (string) ($body['csrf_token'] ?? ''))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $thirdpartyId = trim((string) ($body['thirdpartyId'] ?? ''));
        if ('' === $thirdpartyId) {
            return new JsonResponse(['ok' => false, 'error' => 'Tiers Dolibarr manquant.'], 422);
        }

        // Le tiers est revalidé côté serveur : jamais d'écriture d'un ID
        // client non vérifié dans Dolibarr.
        $tiers = $this->dolibarr->findById($thirdpartyId);
        if (null === $tiers) {
            return new JsonResponse(['ok' => false, 'error' => 'Tiers Dolibarr introuvable.'], 422);
        }

        // Unicité : deux prospects ne peuvent pas partager un même tiers.
        $existant = $this->prospects->findOneBy(['idDolibarr' => (string) $tiers['id']]);
        if (null !== $existant) {
            $existingId = $existant->getId();

            return new JsonResponse([
                'ok' => false,
                'error' => sprintf('Ce tiers Dolibarr est déjà lié au prospect id %d.', $existingId ?? 0),
                'existingId' => $existingId,
                'existingRedirect' => $existingId ? $this->generateUrl('app_user_prospects_show', ['id' => $existingId]) : null,
            ], 409);
        }

        $prospect = new Prospect();
        // findById renvoie déjà le tiers normalisé.
        $prospect->setNom((string) ($tiers['nom'] ?? ''));
        $prospect->setCleEntreprise('dolibarr:'.$tiers['id'].':'.uniqid());
        $prospect->setIdDolibarr((string) $tiers['id']);
        $prospect->setSiren($tiers['siren']);
        $prospect->setSiret($tiers['siret']);
        $prospect->setAdresse($tiers['adresse']);
        $prospect->setCodePostal($tiers['codePostal']);
        $prospect->setVille($tiers['ville']);
        $prospect->setEmail($tiers['email']);
        $prospect->setTelephone($tiers['telephone']);
        $this->em->persist($prospect);
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'redirect' => $this->generateUrl('app_user_prospects_update', ['id' => $prospect->getId()]),
        ]);
    }

    /**
     * Re-géocode le prospect si adresse / CP / ville ont été modifiés par le
     * formulaire. Résolution ambiguë ou échec API : les anciennes coordonnées
     * sont conservées plutôt que perdues.
     *
     * @param array{0: ?string, 1: ?string, 2: ?string} $avant
     */
    private function reGeocoderSiAdresseChangee(Prospect $prospect, array $avant): void
    {
        $apres = [$prospect->getAdresse(), $prospect->getCodePostal(), $prospect->getVille()];
        if ($avant === $apres) {
            return;
        }

        $coords = $this->adresseApi->geocode(
            (string) ($apres[0] ?? ''),
            (string) ($apres[1] ?? ''),
            (string) ($apres[2] ?? ''),
        );
        if (null !== $coords) {
            $prospect->setLatitude((string) $coords['lat']);
            $prospect->setLongitude((string) $coords['lon']);
        }
    }

    /**
     * Écrase les champs du prospect avec les valeurs normalisées de l'API.
     * Recalcule lat/lon via API Adresse si l'API n'en a pas fourni.
     *
     * @param array<string, mixed> $row
     */
    private function applyAnnuaire(Prospect $prospect, array $row): void
    {
        $data = $this->annuaire->normalize($row);
        $prospect->setNom((string) ($data['nom'] ?? ''));
        $prospect->setSiren($data['siren']);
        $prospect->setSiret($data['siret']);
        $prospect->setNaf($data['naf']);
        $prospect->setAdresse($data['adresse']);
        $prospect->setCodePostal($data['code_postal']);
        $prospect->setVille($data['ville']);
        $prospect->setPays($data['pays']);
        $prospect->setRcsRm($this->annuaire->buildRcs($data['siren'], $data['dept']));
        $prospect->setNumTva($this->annuaire->computeTva($data['siren']));

        // Coordonnées GPS : privilégie l'API si fournies, sinon re-géocode.
        if (null !== $data['lat'] && null !== $data['lon']) {
            $prospect->setLatitude($data['lat']);
            $prospect->setLongitude($data['lon']);
        } else {
            $coords = $this->adresseApi->geocode(
                (string) ($data['adresse'] ?? ''),
                (string) ($data['code_postal'] ?? ''),
                (string) ($data['ville'] ?? ''),
            );
            if (null !== $coords) {
                $prospect->setLatitude($coords['lat']);
                $prospect->setLongitude($coords['lon']);
            }
        }
    }

    #[Route('/submit', name: 'app_user_prospects_submit')]
    public function submit(Request $request): Response
    {
        $prospect = new Prospect();
        $etapes = $this->etapesProduit($request, $prospect);

        $form = $this->createForm(ProspectType::class, $prospect, ['mode' => 'submit', 'etapes' => $etapes, 'prospect_id' => 0]);
        $this->initialiserFormulaire($form, $prospect, $etapes);
        $retour = $this->generateUrl('app_user_prospects');
        $form->get('retour')->setData($retour);
        $form->handleRequest($request);
        $this->appliquerContacteEtDate($form);
        if ($form->isSubmitted() && $form->isValid() && $this->appliquerVaguesEtPipeline($prospect, $form, $etapes)) {
            $prospect->setCleEntreprise('saisie:'.uniqid());
            $this->em->persist($prospect);
            $this->em->flush();

            // Après création, on ouvre la fiche de modification pour finaliser
            // (étapes pipeline, produits…). Le contexte de retour y mène ensuite
            // naturellement.
            return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospect->getId()]);
        }

        return $this->renderLayout('prospects/edit.html.twig', 'Nouveau prospect', [
            'mode' => 'submit',
            'form' => $form,
            'etapes' => $etapes,
            'vagueCourante' => $prospect->vagueCourante(),
            'retour' => $retour,
        ]);
    }

    #[Route('/update/{id}', name: 'app_user_prospects_update')]
    public function update(int $id, Request $request): Response
    {
        $prospect = $this->prospects->find($id);
        if (!$prospect) {
            return $this->redirectToRoute('app_user_prospects');
        }

        // Localisation avant soumission : si l'adresse change, on re-géocode.
        $adresseAvant = [
            $prospect->getAdresse(), $prospect->getCodePostal(), $prospect->getVille(),
        ];

        $etapes = $this->etapesProduit($request, $prospect);

        $form = $this->createForm(ProspectType::class, $prospect, ['mode' => 'update', 'etapes' => $etapes, 'prospect_id' => $prospect->getId()]);
        $this->initialiserFormulaire($form, $prospect, $etapes);
        $retour = $this->generateUrl('app_user_prospects_show', ['id' => $id]);
        $form->get('retour')->setData($retour);
        $form->handleRequest($request);
        if ('' === $form->get('logo')->getData()) {
            $prospect->setLogo(null);
        }
        $this->appliquerContacteEtDate($form);
        $this->appliquerEmailDepuisContactPrincipal($prospect, $form);
        $this->appliquerTelephoneDepuisContactPrincipal($prospect, $form);
        $this->appliquerLinkedinDepuisContactPrincipal($prospect, $form);
        if ($form->isSubmitted() && $form->isValid() && $this->appliquerVaguesEtPipeline($prospect, $form, $etapes)) {
            $this->reGeocoderSiAdresseChangee($prospect, $adresseAvant);
            $this->em->flush();

            return $this->redirect(ContexteRetour::assainir($form->get('retour')->getData())
                ?? $this->generateUrl('app_user_prospects_show', ['id' => $id]));
        }

        return $this->renderLayout('prospects/edit.html.twig', 'Modification = '.$prospect->getNom(), [
            'routedelete' => 'app_user_prospects_delete',
            'routeshow' => 'app_user_prospects_show',
            'routeProduitDelete' => 'app_user_prospects_produits_delete',
            'mode' => 'update',
            'form' => $form,
            'etapes' => $etapes,
            'prospect' => $prospect,
            'vagueCourante' => $prospect->vagueCourante(),
            'retour' => $retour,
            'formProduits' => $this->formProduits($prospect),
            'formAjoutProduit' => $this->formAjoutProduit($prospect),
        ]);
    }

    #[Route('/documents/{docId}/produit', name: 'app_user_prospects_document_produit', methods: ['POST'])]
    public function documentProduit(int $docId, Request $request): JsonResponse
    {
        $doc = $this->em->find(\App\Entity\ProspectDocument::class, $docId);
        if (!$doc) {
            return new JsonResponse(['ok' => false, 'error' => 'Document introuvable.'], 404);
        }

        if (!$this->isCsrfTokenValid('doc-produit-'.$docId, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $produitId = trim((string) $request->request->get('produit'));
        if ('' !== $produitId) {
            if (!in_array($doc->getType(), \App\Entity\ProspectDocument::TYPES_ASSOCIABLES, true)) {
                return new JsonResponse([
                    'ok' => false,
                    'error' => 'Seuls les devis et commandes sont associables à un produit.',
                ], 422);
            }

            $produit = $this->produits->find((int) $produitId);
            if (!$produit) {
                return new JsonResponse(['ok' => false, 'error' => 'Produit introuvable.'], 404);
            }

            $doc->setProduit($produit);
        } else {
            $doc->setProduit(null);
        }

        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /**
     * Saisie manuelle d'un devis ou d'une commande sur un prospect, hors
     * contexte Dolibarr : date, montant HT et produit associé. Stocké dans
     * ProspectDocument avec le préfixe `manuel:` (jamais synchronisé ni
     * purgé par la synchro Dolibarr).
     */
    #[Route('/{prospectId}/documents/manuel', name: 'app_user_prospects_document_manuel', methods: ['POST'])]
    public function documentManuel(int $prospectId, Request $request): JsonResponse
    {
        $prospect = $this->prospects->find($prospectId);
        if (!$prospect) {
            return new JsonResponse(['ok' => false, 'error' => 'Prospect introuvable.'], 404);
        }

        if (!$this->isCsrfTokenValid('doc-manuel-'.$prospectId, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $type = (string) $request->request->get('type');
        if (!\in_array($type, \App\Entity\ProspectDocument::TYPES_ASSOCIABLES, true)) {
            return new JsonResponse(['ok' => false, 'error' => 'Type invalide (Devis ou Commande attendu).'], 422);
        }

        $date = \DateTime::createFromFormat('Y-m-d', (string) $request->request->get('date'));
        if (!$date) {
            return new JsonResponse(['ok' => false, 'error' => 'Date invalide.'], 422);
        }

        $montant = $request->request->get('montantHt');
        if (null === $montant || '' === trim((string) $montant) || !is_numeric((string) $montant)) {
            return new JsonResponse(['ok' => false, 'error' => 'Montant HT invalide.'], 422);
        }

        $produit = null;
        $produitId = trim((string) $request->request->get('produit'));
        if ('' !== $produitId) {
            $produit = $this->produits->find((int) $produitId);
            if (!$produit) {
                return new JsonResponse(['ok' => false, 'error' => 'Produit introuvable.'], 404);
            }
        }

        $doc = (new \App\Entity\ProspectDocument())
            ->setProspect($prospect)
            ->setType($type)
            ->setDolibarrId('manuel:'.uniqid())
            ->setRef('Manuel')
            ->setDateDoc($date)
            ->setTotalHt((float) $montant)
            ->setProduit($produit);
        $this->em->persist($doc);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/documents/{docId}/manuel/update', name: 'app_user_prospects_document_manuel_update', methods: ['POST'])]
    public function documentManuelUpdate(int $docId, Request $request): JsonResponse
    {
        $doc = $this->em->find(\App\Entity\ProspectDocument::class, $docId);
        if (!$doc || !$doc->isManuel()) {
            return new JsonResponse(['ok' => false, 'error' => 'Document introuvable.'], 404);
        }

        if (!$this->isCsrfTokenValid('doc-manuel-update-'.$docId, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $type = (string) $request->request->get('type');
        if (!\in_array($type, \App\Entity\ProspectDocument::TYPES_ASSOCIABLES, true)) {
            return new JsonResponse(['ok' => false, 'error' => 'Type invalide (Devis ou Commande attendu).'], 422);
        }

        $date = \DateTime::createFromFormat('Y-m-d', (string) $request->request->get('date'));
        if (!$date) {
            return new JsonResponse(['ok' => false, 'error' => 'Date invalide.'], 422);
        }

        $montant = $request->request->get('montantHt');
        if (null === $montant || '' === trim((string) $montant) || !is_numeric((string) $montant)) {
            return new JsonResponse(['ok' => false, 'error' => 'Montant HT invalide.'], 422);
        }

        // Champ absent (ancienne page en cache sans le champ produit) : on
        // conserve le produit existant. Champ vide : dissociation explicite.
        $produitRaw = $request->request->get('produit');
        if (null === $produitRaw) {
            $produit = $doc->getProduit();
        } else {
            $produit = null;
            $produitId = trim((string) $produitRaw);
            if ('' !== $produitId) {
                $produit = $this->produits->find((int) $produitId);
                if (!$produit) {
                    return new JsonResponse(['ok' => false, 'error' => 'Produit introuvable.'], 404);
                }
            }
        }

        $doc
            ->setType($type)
            ->setDateDoc($date)
            ->setTotalHt((float) $montant)
            ->setProduit($produit);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/documents/{docId}/manuel/delete', name: 'app_user_prospects_document_manuel_delete', methods: ['POST'])]
    public function documentManuelDelete(int $docId, Request $request): JsonResponse
    {
        $doc = $this->em->find(\App\Entity\ProspectDocument::class, $docId);
        if (!$doc) {
            return new JsonResponse(['ok' => false, 'error' => 'Document introuvable.'], 404);
        }

        if (!$this->isCsrfTokenValid('doc-manuel-del-'.$docId, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        if (!$doc->isManuel()) {
            return new JsonResponse(['ok' => false, 'error' => 'Seules les saisies manuelles sont supprimables ici.'], 422);
        }

        $this->em->remove($doc);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/delete/{id}', name: 'app_user_prospects_delete', methods: ['POST'])]
    public function delete(int $id, Request $request): Response
    {
        $prospect = $this->prospects->find($id);
        if (!$prospect) {
            return $this->redirectToRoute('app_user_prospects');
        }

        return $this->deleteEntity($request, $prospect, $id, 'delete-prospect', 'prospects', $this->em, [
            'list' => 'app_user_prospects',
            'update' => 'app_user_prospects_update',
        ]);
    }

    /**
     * Retour après suppression : liste prospects nue. La sélection de la
     * liste est replacée côté client depuis localStorage (voir app.js),
     * sans passer par le contexte de navigation en session.
     */
    private function redirectAfterDelete(Request $request, string $listRoute): RedirectResponse
    {
        unset($request, $listRoute);

        return $this->redirectToRoute('app_user_prospects');
    }

    #[Route('/toggle-contacte/{id}', name: 'app_user_prospects_toggle_contacte', methods: ['POST'])]
    public function toggleContacte(int $id, Request $request): JsonResponse
    {
        $prospect = $this->prospects->find($id);
        if (!$prospect) {
            return new JsonResponse(['ok' => false, 'error' => 'Prospect introuvable.'], 404);
        }

        if (!$this->isCsrfTokenValid('toggle-contacte-prospect'.$id, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        // Bascule booléenne simple : null est représenté comme « Non contacté »
        // (false) au premier clic ; ensuite true ↔ false. Pas de cycle à 3
        // valeurs : un switch on/off ne distingue pas 3 états.
        $actuel = $prospect->getContacte();
        $prospect->setContacte(true === $actuel ? false : true);
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'contacte' => $prospect->getContacte(),
            'datePremierContact' => $prospect->getDatePremierContact()?->format('Y-m-d'),
            'contactePar' => $prospect->getContactePar()?->getUsername(),
        ]);
    }

    #[Route('/toggle-customer/{id}', name: 'app_user_prospects_toggle_customer', methods: ['POST'])]
    public function toggleCustomer(int $id, Request $request): JsonResponse
    {
        $prospect = $this->prospects->find($id);
        if (!$prospect) {
            return new JsonResponse(['ok' => false, 'error' => 'Prospect introuvable.'], 404);
        }

        if (!$this->isCsrfTokenValid('toggle-customer-prospect'.$id, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        // Bascule booléenne simple, comme le flag « Contacté ».
        $prospect->setCustomer(!$prospect->isCustomer());
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'customer' => $prospect->isCustomer(),
        ]);
    }

    private function qualifieLabel(QualificationProduit $valeur): string
    {
        return $valeur->label();
    }

    private function qualifieColor(QualificationProduit $valeur): string
    {
        return $valeur->color();
    }

    #[Route('/toggle-produit/{prospectId}/{produitId}', name: 'app_user_prospects_toggle_produit', methods: ['POST'])]
    public function toggleProduit(int $prospectId, int $produitId, Request $request): JsonResponse
    {
        $prospect = $this->prospects->find($prospectId);
        if (!$prospect) {
            return new JsonResponse(['ok' => false, 'error' => 'Prospect introuvable.'], 404);
        }

        $produit = $this->produits->find($produitId);
        if (!$produit) {
            return new JsonResponse(['ok' => false, 'error' => 'Produit introuvable.'], 404);
        }

        if (!$this->isCsrfTokenValid('toggle-produit-prospect-'.$prospectId.'-'.$produitId, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $prospectProduit = $this->prospectProduits->findByProspectAndProduit($prospectId, $produitId);
        if (!$prospectProduit) {
            $prospectProduit = new \App\Entity\ProspectProduit();
            $prospectProduit->setProspect($prospect);
            $prospectProduit->setProduit($produit);
            $prospectProduit->setQualifie(QualificationProduit::OUI);
            $this->em->persist($prospectProduit);
        } else {
            $prospectProduit->setQualifie($prospectProduit->getQualifie()->suivant());
        }
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'qualifie' => $prospectProduit->getQualifie()->value,
            'label' => $prospectProduit->getQualifie()->label(),
            'color' => $prospectProduit->getQualifie()->color(),
        ]);
    }

    #[Route('/add-produit/{prospectId}/{produitId}', name: 'app_user_prospects_add_produit', methods: ['POST'])]
    public function addProduit(int $prospectId, int $produitId, Request $request): JsonResponse
    {
        $prospect = $this->prospects->find($prospectId);
        if (!$prospect) {
            return new JsonResponse(['ok' => false, 'error' => 'Prospect introuvable.'], 404);
        }

        $produit = $this->produits->find($produitId);
        if (!$produit) {
            return new JsonResponse(['ok' => false, 'error' => 'Produit introuvable.'], 404);
        }

        if (!$this->isCsrfTokenValid('add-produit-prospect-'.$prospectId.'-'.$produitId, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $prospectProduit = $this->prospectProduits->findByProspectAndProduit($prospectId, $produitId);
        if ($prospectProduit) {
            return new JsonResponse(['ok' => false, 'error' => 'Produit déjà liée à ce prospect.'], 409);
        }

        $prospectProduit = new \App\Entity\ProspectProduit();
        $prospectProduit->setProspect($prospect);
        $prospectProduit->setProduit($produit);
        $prospectProduit->setQualifie(QualificationProduit::NON);
        $this->em->persist($prospectProduit);
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'qualifie' => $prospectProduit->getQualifie()->value,
            'label' => $prospectProduit->getQualifie()->label(),
            'color' => $prospectProduit->getQualifie()->color(),
            'produitId' => $produitId,
            'produitNom' => $produit->getTitre(),
        ]);
    }

    #[Route('/{id}/vagues', name: 'app_user_prospects_ajouter_vague', methods: ['POST'])]
    public function ajouterVague(int $id, Request $request): JsonResponse
    {
        if (!$this->isCsrfTokenValid('ajouter-vague-prospect-'.$id, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $prospect = $this->prospects->find($id);
        if (null === $prospect) {
            return new JsonResponse(['ok' => false, 'error' => 'Prospect introuvable.'], 404);
        }

        $sprint = $this->sprints->find((int) $request->request->get('sprint', 0));
        if (null === $sprint) {
            return new JsonResponse(['ok' => false, 'error' => 'Vague introuvable.'], 404);
        }

        foreach ($prospect->getSprints() as $lien) {
            if ($lien->getSprint()?->getId() === $sprint->getId()) {
                return new JsonResponse(['ok' => false, 'error' => 'Le prospect est déjà dans cette vague.'], 409);
            }
        }

        $lien = new ProspectSprint();
        $lien->setSprint($sprint);
        $prospect->addSprint($lien);
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'vague' => $sprint->getNumero(),
            'libelle' => $sprint->getLibelle(),
            'nbVagues' => \count($prospect->getSprints()),
        ]);
    }

    #[Route('/cycle-etape', name: 'app_user_prospects_cycle_etape', methods: ['POST'])]
    public function cycleEtape(Request $request): JsonResponse
    {
        $prospectId = (int) $request->request->get('prospect', 0);
        $etapeId = (int) $request->request->get('etape', 0);

        if (!$this->isCsrfTokenValid('cycle-etape-prospect-'.$prospectId, (string) $request->request->get('_csrf_token'))) {
            return new JsonResponse(['ok' => false, 'error' => 'Token CSRF invalide.'], 403);
        }

        $prospect = $this->prospects->find($prospectId);
        if (null === $prospect) {
            return new JsonResponse(['ok' => false, 'error' => 'Prospect introuvable.'], 404);
        }

        $lien = $prospect->vagueCourante();
        if (null === $lien) {
            return new JsonResponse(['ok' => false, 'error' => 'Aucune vague courante.'], 409);
        }

        $etape = null;
        foreach ($lien->getSprint()?->getPipeline()?->getEtapes() ?? [] as $e) {
            if ($e->getId() === $etapeId) {
                $etape = $e;
                break;
            }
        }
        if (null === $etape) {
            return new JsonResponse(['ok' => false, 'error' => 'Étape hors pipeline.'], 404);
        }

        $actuel = $lien->statutPour($etape);
        $suivant = PipelineStatut::suivant($actuel);
        $lien->definirStatut($etape, $suivant);
        $this->em->flush();

        return new JsonResponse([
            'ok' => true,
            'statut' => $suivant,
            'label' => PipelineStatut::label($suivant),
            'color' => PipelineStatut::color($suivant),
            'date' => $lien->valeurPour($etape)?->dateEtAuteur(),
        ]);
    }

    /**
     * Étapes du pipeline produit : celles de la vague sélectionnée dans la
     * requête (saisie) ou, à défaut, celles de la vague courante du prospect.
     * À défaut de vague du tout, on retombe sur le pipeline par défaut si la
     * requête porte des champs pipeline (permet d'afficher le message
     * « sélectionnez au moins une vague »). Aucune vague => aucun champ.
     *
     * @return array<int, PipelineEtape>
     */
    private function etapesProduit(Request $request, Prospect $prospect): array
    {
        $selection = $this->selectionSprints($request);
        $pipeline = null;

        if (null !== $selection && [] !== $selection) {
            $plusHaute = null;
            foreach ($selection as $idSprint) {
                $sprint = $this->sprints->find($idSprint);
                if (null === $sprint) {
                    continue;
                }
                if (null === $plusHaute || (int) $sprint->getNumero() > (int) $plusHaute->getNumero()) {
                    $plusHaute = $sprint;
                }
            }
            $pipeline = $plusHaute?->getPipeline() ?? $this->pipelines->getDefault();
        }

        if (null === $pipeline) {
            $lien = $prospect->vagueCourante();
            $pipeline = null !== $lien ? ($lien->getSprint()?->getPipeline() ?? $this->pipelines->getDefault()) : null;
        }

        if (null === $pipeline && $this->saisiePipeline($request)) {
            $pipeline = $this->pipelines->getDefault();
        }

        return null === $pipeline ? [] : $pipeline->getEtapes()->toArray();
    }

    /**
     * La requête porte-t-elle des champs de pipeline (statut ou date) ?
     */
    private function saisiePipeline(Request $request): bool
    {
        if (!$request->isMethod('POST')) {
            return false;
        }

        $donnees = $request->request->all();
        if (!isset($donnees['prospect']) || !is_array($donnees['prospect'])) {
            return false;
        }

        foreach (array_keys($donnees['prospect']) as $champ) {
            if (preg_match('/^(etape|dateEtape)\d+$/', (string) $champ)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Identifiants de vagues soumis dans le formulaire (null si la requête
     * ne porte pas la saisie du formulaire prospect).
     *
     * @return array<int>|null
     */
    private function selectionSprints(Request $request): ?array
    {
        if (!$request->isMethod('POST')) {
            return null;
        }

        $donnees = $request->request->all();
        if (!isset($donnees['prospect']) || !is_array($donnees['prospect'])) {
            return null;
        }

        $ids = [];
        $brut = $donnees['prospect']['sprints'] ?? null;
        if (is_iterable($brut)) {
            foreach ($brut as $id) {
                $entier = filter_var($id, FILTER_VALIDATE_INT, ['flags' => FILTER_NULL_ON_FAILURE]);
                if (null !== $entier) {
                    $ids[] = $entier;
                }
            }
        }

        return $ids;
    }

    /**
     * Valeurs initiales du formulaire : vagues sélectionnées et statuts du
     * pipeline de la vague courante (champs non mappés sur Prospect).
     *
     * @param FormInterface<Prospect>   $form
     * @param array<int, PipelineEtape> $etapes
     */
    private function initialiserFormulaire(FormInterface $form, Prospect $prospect, array $etapes): void
    {
        $sprints = [];
        foreach ($prospect->getSprints() as $lien) {
            if (null !== $lien->getSprint()) {
                $sprints[] = $lien->getSprint();
            }
        }
        $form->get('sprints')->setData($sprints);

        $courant = $prospect->vagueCourante();
        foreach ($etapes as $etape) {
            $form->get('etape'.$etape->getId())->setData(null !== $courant ? $courant->statutPour($etape) : PipelineStatut::A_FAIRE);
            $form->get('dateEtape'.$etape->getId())->setData(null !== $courant ? $courant->datePour($etape) : null);
        }
    }

    /**
     * Applique la sélection de vagues puis les valeurs du pipeline sur la
     * vague courante. Renvoie false (avec une erreur de formulaire) si un
     * statut est renseigné alors qu'aucune vague n'est sélectionnée.
     *
     * @param FormInterface<Prospect>   $form
     * @param array<int, PipelineEtape> $etapes
     */
    private function appliquerVaguesEtPipeline(Prospect $prospect, FormInterface $form, array $etapes): bool
    {
        $this->synchroniserVagues($prospect, $form->get('sprints')->getData());

        $renseigne = false;
        foreach ($etapes as $etape) {
            $statut = (int) $form->get('etape'.$etape->getId())->getData();
            $date = $form->get('dateEtape'.$etape->getId())->getData();
            $renseigne = $renseigne || $statut > PipelineStatut::A_FAIRE || null !== $date;
        }

        $lien = $prospect->vagueCourante();
        if (null === $lien) {
            if ($renseigne && [] !== $etapes) {
                $form->get('etape'.$etapes[0]->getId())->addError(new FormError('Sélectionnez au moins une vague de traitement pour renseigner le pipeline.'));
            }

            return !$renseigne;
        }

        // Garde-fou : les champs ont été construits pour le pipeline de la
        // vague soumise ; s'il diffère de celle retenue, on n'écrit rien.
        $pipelineLien = $lien->getSprint()?->getPipeline();
        if (null !== $pipelineLien && [] !== $etapes && null !== $etapes[0]->getPipeline() && $pipelineLien->getId() !== $etapes[0]->getPipeline()->getId()) {
            return true;
        }

        foreach ($etapes as $etape) {
            $statut = (int) $form->get('etape'.$etape->getId())->getData();
            $date = $form->get('dateEtape'.$etape->getId())->getData();
            $lien->definirValeur($etape, $statut, $date);
        }

        return true;
    }

    /**
     * Recrée ou retire les liens prospect↔vague selon la sélection du formulaire
     * (orphanRemoval de la collection s'occupe des suppressions au flush).
     */
    private function synchroniserVagues(Prospect $prospect, mixed $selection): void
    {
        $choisies = [];
        if (is_iterable($selection)) {
            foreach ($selection as $sprint) {
                if ($sprint instanceof Sprint && null !== $sprint->getId()) {
                    $choisies[(int) $sprint->getId()] = $sprint;
                }
            }
        }

        foreach ($prospect->getSprints()->toArray() as $lien) {
            $idSprint = $lien->getSprint()?->getId();
            if (null === $idSprint || !isset($choisies[(int) $idSprint])) {
                $prospect->removeSprint($lien);

                continue;
            }
            unset($choisies[(int) $idSprint]);
        }

        foreach ($choisies as $sprint) {
            $lien = new ProspectSprint();
            $lien->setSprint($sprint);
            $prospect->addSprint($lien);
        }
    }

    /**
     * @return array{
     *     campagne: int|null,
     *     sprint: int|null,
     *     userId: int|null,
     *     contacte: string|null,
     *     customer: string|null,
     *     produit: int|null,
     *     qualifie: string|null,
     *     statut: string|null,
     *     recherche: string
     * }
     */
    private function lireFiltres(Request $request): array
    {
        $contacte = trim((string) $request->query->get('contacte', ''));
        if (!\in_array($contacte, ['', 'oui', 'non'], true)) {
            $contacte = '';
        }

        $customer = trim((string) $request->query->get('customer', ''));
        if (!\in_array($customer, ['', 'oui', 'non'], true)) {
            $customer = '';
        }

        $qualifie = trim((string) $request->query->get('qualifie', ''));
        if (null === QualificationProduit::depuisFiltre($qualifie)) {
            $qualifie = '';
        }

        $statut = trim((string) $request->query->get('statut', ''));
        if (!\in_array($statut, ['', 'retard', 'aujourdhui', 'avenir', 'faites'], true)) {
            $statut = '';
        }

        return [
            'campagne' => $this->paramEntier($request, 'campagne'),
            'sprint' => $this->paramEntier($request, 'sprint'),
            'userId' => $this->paramEntier($request, 'utilisateur'),
            'contacte' => '' === $contacte ? null : $contacte,
            'customer' => '' === $customer ? null : $customer,
            'produit' => $this->paramEntier($request, 'produit'),
            'cible' => $this->paramEntier($request, 'cible'),
            'qualifie' => '' === $qualifie ? null : $qualifie,
            'statut' => '' === $statut ? null : $statut,
            'recherche' => $this->paramTexte($request, 'q'),
        ];
    }

    /**
     * Entier de requête tolérant aux valeurs vides (« Toutes » = '') ou non
     * numériques : renvoie null au lieu de lever une exception.
     */
    private function paramEntier(Request $request, string $nom): ?int
    {
        $valeur = $this->paramTexte($request, $nom);
        if ('' === $valeur) {
            return null;
        }

        $entier = filter_var($valeur, FILTER_VALIDATE_INT, ['flags' => FILTER_NULL_ON_FAILURE]);

        return null === $entier ? null : $entier;
    }

    private function paramTexte(Request $request, string $nom): string
    {
        $valeur = $request->query->all()[$nom] ?? null;
        if (!is_scalar($valeur)) {
            return '';
        }

        return trim((string) $valeur);
    }

    /**
     * Synchronise datePremierContact avec contacte lors de la soumission :
     *  - contacte = true  + date vide → pose aujourd'hui
     *  - contacte = false              → vide la date
     * (Le setter entité fait la même chose via setContacte ; mais ici, on
     * agit directement sur les valeurs du formulaire sans repasser par le
     * setter, pour préserver une date explicitement saisie par l'utilisateur.)
     */
    /**
     * Synchronise datePremierContact avec contacte lors de la soumission :
     *  - contacte = true  + date vide → pose aujourd'hui
     *  - contacte = false              → vide la date
     *
     * @param FormInterface<Prospect> $form
     */
    private function appliquerContacteEtDate(FormInterface $form): void
    {
        if (!$form->isSubmitted() || !$form->isValid()) {
            return;
        }

        $contacte = $form->get('contacte')->getData();
        $date = $form->get('datePremierContact')->getData();
        $data = $form->getData();
        if (true === $contacte && null === $date) {
            $data->setDatePremierContact(new \DateTime());
        } elseif (false === $contacte) {
            $data->setDatePremierContact(null);
        }
    }

    /**
     * Initialise l'email du prospect avec celui du contact principal si le champ
     * est vide. Concerne uniquement l'update : à la création, le prospect n'a
     * pas encore de contacts.
     *
     * @param FormInterface<Prospect> $form
     */
    private function appliquerEmailDepuisContactPrincipal(Prospect $prospect, FormInterface $form): void
    {
        if (!$form->isSubmitted() || !$form->isValid()) {
            return;
        }

        $data = $form->getData();
        if (null !== $data->getEmail() && '' !== trim($data->getEmail())) {
            return;
        }

        $principal = $prospect->getContactPrincipal();
        if (null !== $principal && null !== $principal->getEmail() && '' !== trim((string) $principal->getEmail())) {
            $data->setEmail($principal->getEmail());
        }
    }

    /**
     * Initialise le téléphone du prospect avec celui du contact principal
     * (préférence : `telephone` formaté, à défaut `telephoneBrut`) si le champ
     * est vide.
     *
     * @param FormInterface<Prospect> $form
     */
    private function appliquerTelephoneDepuisContactPrincipal(Prospect $prospect, FormInterface $form): void
    {
        if (!$form->isSubmitted() || !$form->isValid()) {
            return;
        }

        $data = $form->getData();
        if (null !== $data->getTelephone() && '' !== trim($data->getTelephone())) {
            return;
        }

        $principal = $prospect->getContactPrincipal();
        if (null === $principal) {
            return;
        }

        $tel = $principal->getTelephone() ?: $principal->getTelephoneBrut();
        if (null !== $tel && '' !== trim($tel)) {
            $data->setTelephone($tel);
        }
    }

    /**
     * Initialise le LinkedIn du prospect avec celui du contact principal si
     * le champ est vide.
     *
     * @param FormInterface<Prospect> $form
     */
    private function appliquerLinkedinDepuisContactPrincipal(Prospect $prospect, FormInterface $form): void
    {
        if (!$form->isSubmitted() || !$form->isValid()) {
            return;
        }

        $data = $form->getData();
        if (null !== $data->getLinkedinUrl() && '' !== trim($data->getLinkedinUrl())) {
            return;
        }

        $principal = $prospect->getContactPrincipal();
        if (null === $principal) {
            return;
        }

        $url = $principal->getLinkedinUrl();
        if (null !== $url && '' !== trim($url)) {
            $data->setLinkedinUrl($url);
        }
    }

    #[Route('/{prospectId}/produits/submit', name: 'app_user_prospects_produits_submit', methods: ['POST'])]
    public function produitSubmit(int $prospectId, Request $request): Response
    {
        $prospect = $this->prospects->find($prospectId);
        if (!$prospect) {
            return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospectId]);
        }

        $prospectProduit = new \App\Entity\ProspectProduit();
        $prospectProduit->setProspect($prospect);

        $form = $this->createForm(\App\Form\ProspectProduitType::class, $prospectProduit);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            foreach ($prospect->getProspectProduits() as $existing) {
                if ($existing->getProduit()?->getId() === $prospectProduit->getProduit()?->getId()) {
                    $this->addFlash('error', 'Ce produit est déjà associée.');

                    return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospectId]);
                }
            }

            $this->em->persist($prospectProduit);
            $this->em->flush();

            return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospectId]);
        }

        return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospectId]);
    }

    #[Route('/{prospectId}/produits/update/{linkId}', name: 'app_user_prospects_produits_update', methods: ['POST'])]
    public function produitUpdate(int $prospectId, int $linkId, Request $request): Response
    {
        $prospect = $this->prospects->find($prospectId);
        if (!$prospect) {
            return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospectId]);
        }

        $prospectProduit = $this->em->find(\App\Entity\ProspectProduit::class, $linkId);
        if (!$prospectProduit) {
            return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospectId]);
        }

        $form = $this->createForm(\App\Form\ProspectProduitType::class, $prospectProduit);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->em->flush();

            return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospectId]);
        }

        return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospectId]);
    }

    #[Route('/{prospectId}/produits/delete/{linkId}', name: 'app_user_prospects_produits_delete', methods: ['POST'])]
    public function produitDelete(int $prospectId, int $linkId, Request $request): Response
    {
        $prospectProduit = $this->em->find(\App\Entity\ProspectProduit::class, $linkId);
        if (!$prospectProduit) {
            return $this->redirectToRoute('app_user_prospects_update', ['id' => $prospectId]);
        }

        return $this->deleteEntity($request, $prospectProduit, $linkId, 'prospect-produit', 'produit', $this->em, [
            'list' => 'app_user_prospects_update',
            'update' => 'app_user_prospects_produits_update',
            'successRoute' => 'app_user_prospects_update',
            'successRouteParams' => ['id' => $prospectId],
        ]);
    }

    /**
     * @return array<int, FormView>
     */
    private function formProduits(Prospect $prospect, array $formProduitsSoumis = []): array
    {
        $formProduits = [];
        foreach ($prospect->getProspectProduits() as $prospectProduit) {
            $linkId = (int) $prospectProduit->getId();
            $produitId = $prospectProduit->getProduit()?->getId();
            $formProduits[$linkId] = ($formProduitsSoumis[$linkId] ?? $this->createForm(\App\Form\ProspectProduitType::class, $prospectProduit, [
                'action' => $this->generateUrl('app_user_prospects_produits_update', ['prospectId' => $prospect->getId(), 'linkId' => $linkId]),
                'prospect' => $prospect,
                'excluded_produit_id' => $produitId,
            ]))->createView();
        }

        return $formProduits;
    }

    private function formAjoutProduit(Prospect $prospect): FormView
    {
        $prospectProduit = new \App\Entity\ProspectProduit();
        $prospectProduit->setProspect($prospect);

        return $this->createForm(\App\Form\ProspectProduitType::class, $prospectProduit, [
            'action' => $this->generateUrl('app_user_prospects_produits_submit', ['prospectId' => $prospect->getId()]),
            'prospect' => $prospect,
        ])->createView();
    }
}
