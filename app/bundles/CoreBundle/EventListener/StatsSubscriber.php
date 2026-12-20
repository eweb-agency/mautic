<?php

namespace Mautic\CoreBundle\EventListener;

use Doctrine\ORM\EntityManager;
use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;

class StatsSubscriber extends CommonStatsSubscriber
{
    public function __construct(CorePermissions $security, EntityManager $entityManager)
    {
        parent::__construct($security, $entityManager);

        foreach ([AuditLog::class, IpAddress::class] as $entityClass) {
            $repository                                     = $entityManager->getRepository($entityClass);
            $this->repositories[]                           = $repository;
            $this->permissions[$repository->getTableName()] = ['admin'];
        }
    }
}
