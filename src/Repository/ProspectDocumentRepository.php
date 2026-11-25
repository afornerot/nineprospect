<?php

namespace App\Repository;

use App\Entity\Prospect;
use App\Entity\ProspectDocument;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProspectDocument>
 */
class ProspectDocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProspectDocument::class);
    }

    /**
     * Documents d'un prospect, groupés par type (Devis, Commande). Les
     * factures ne sont plus synchronisées : les éventuelles lignes
     * historiques sont ignorées (et purgées à la prochaine synchro).
     *
     * @return array<string, list<ProspectDocument>>
     */
    public function parProspect(Prospect $prospect): array
    {
        $documents = [
            ProspectDocument::TYPE_DEVIS => [],
            ProspectDocument::TYPE_COMMANDE => [],
        ];

        $lignes = $this->createQueryBuilder('d')
            ->where('d.prospect = :prospect')
            ->setParameter('prospect', $prospect->getId())
            ->orderBy('d.dateDoc', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->getQuery()
            ->getResult();

        foreach ($lignes as $document) {
            if (isset($documents[$document->getType()])) {
                $documents[$document->getType()][] = $document;
            }
        }

        return $documents;
    }

    /**
     * Document mémorisé portant cette clé (type + id Dolibarr) mais
     * rattaché à un autre prospect : reliquat d'une ancienne liaison du
     * tiers. Null s'il n'y en a pas.
     */
    public function trouverHorsProspect(string $type, string $dolibarrId, Prospect $prospect): ?ProspectDocument
    {
        return $this->createQueryBuilder('d')
            ->where('d.type = :type')
            ->andWhere('d.dolibarrId = :dolibarrId')
            ->andWhere('d.prospect != :prospect')
            ->setParameter('type', $type)
            ->setParameter('dolibarrId', $dolibarrId)
            ->setParameter('prospect', $prospect->getId())
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Supprime les documents synchronisés depuis Dolibarr (déliaison du
     * tiers). Les saisies manuelles du prospect sont conservées.
     */
    public function supprimerParProspect(Prospect $prospect): int
    {
        return $this->createQueryBuilder('d')
            ->delete()
            ->where('d.prospect = :prospect')
            ->andWhere('d.dolibarrId NOT LIKE :manuel')
            ->setParameter('prospect', $prospect->getId())
            ->setParameter('manuel', 'manuel:%')
            ->getQuery()
            ->execute();
    }

    /**
     * Nombre de documents Dolibarr d'un type (Devis, Commande) datés dans la
     * période et associés au produit donné (ou sans filtre produit si null).
     */
    public function countParTypeEtPeriode(string $type, ?\DateTimeInterface $debut, ?\DateTimeInterface $fin, ?int $produitId): int
    {
        $qb = $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->andWhere('d.type = :type')
            ->setParameter('type', $type);

        if (null !== $debut) {
            $qb->andWhere('d.dateDoc >= :debut')->setParameter('debut', $debut);
        }
        if (null !== $fin) {
            // Jour de fin inclus ; immuable pour ne pas modifier l'entité source.
            $finExclue = \DateTimeImmutable::createFromInterface($fin)->modify('+1 day');
            $qb->andWhere('d.dateDoc < :finExclue')->setParameter('finExclue', $finExclue);
        }
        if (null !== $produitId) {
            $qb->andWhere('d.produit = :produit')->setParameter('produit', $produitId);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Somme HT des documents Dolibarr d'un type (Devis, Commande) datés dans
     * la période et associés au produit donné (ou sans filtre produit si
     * null). Mêmes critères que countParTypeEtPeriode().
     */
    public function sommeMontantParTypeEtPeriode(string $type, ?\DateTimeInterface $debut, ?\DateTimeInterface $fin, ?int $produitId): float
    {
        $qb = $this->createQueryBuilder('d')
            ->select('COALESCE(SUM(d.totalHt), 0)')
            ->andWhere('d.type = :type')
            ->setParameter('type', $type);

        if (null !== $debut) {
            $qb->andWhere('d.dateDoc >= :debut')->setParameter('debut', $debut);
        }
        if (null !== $fin) {
            // Jour de fin inclus ; immuable pour ne pas modifier l'entité source.
            $finExclue = \DateTimeImmutable::createFromInterface($fin)->modify('+1 day');
            $qb->andWhere('d.dateDoc < :finExclue')->setParameter('finExclue', $finExclue);
        }
        if (null !== $produitId) {
            $qb->andWhere('d.produit = :produit')->setParameter('produit', $produitId);
        }

        return (float) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Devis et commandes synchronisés, avec leur prospect et leur produit,
     * pour le détail des objectifs du dashboard. Sans date : tous les
     * documents des deux types. `$avecProduit` : uniquement ceux liés à un
     * produit.
     *
     * @return list<ProspectDocument>
     */
    public function pourGestionDepuis(?\DateTimeInterface $debut = null, bool $avecProduit = false): array
    {
        $qb = $this->createQueryBuilder('d')
            ->leftJoin('d.produit', 'p')->addSelect('p')
            ->innerJoin('d.prospect', 'pr')->addSelect('pr')
            ->andWhere('d.type IN (:types)')
            ->setParameter('types', [ProspectDocument::TYPE_DEVIS, ProspectDocument::TYPE_COMMANDE]);

        if ($avecProduit) {
            $qb->andWhere('d.produit IS NOT NULL');
        }

        if (null !== $debut) {
            $qb->andWhere('d.dateDoc >= :debut')
                ->setParameter('debut', $debut);
        }

        return $qb->orderBy('d.dateDoc', 'DESC')
            ->addOrderBy('d.ref', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
