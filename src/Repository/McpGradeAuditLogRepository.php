<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\McpGradeAuditLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<McpGradeAuditLog>
 */
class McpGradeAuditLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, McpGradeAuditLog::class);
    }

    /**
     * @return list<McpGradeAuditLog>
     */
    public function findLatest(int $limit = 50): array
    {
        return $this->createQueryBuilder('l')
            ->orderBy('l.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
