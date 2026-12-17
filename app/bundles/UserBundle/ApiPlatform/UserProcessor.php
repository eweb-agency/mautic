<?php

declare(strict_types=1);

namespace Mautic\UserBundle\ApiPlatform;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * @implements ProcessorInterface<User, User>
 */
final class UserProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private UserPasswordHasherInterface $passwordHasher,
        private UserHelper $userHelper,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $previousUser = $context['previous_data'] ?? null;

        if ($data instanceof User && $this->isForbiddenPromotion($data, $previousUser)) {
            if ($previousUser instanceof User) {
                // The entity is managed: nothing may save the refused role later in the request.
                $data->setRole($previousUser->getRole());
            }

            throw new AccessDeniedHttpException('Only an administrator can grant an administrator role.');
        }

        if ($data instanceof User && null !== $data->getPlainPassword()) {
            $hashedPassword = $this->passwordHasher->hashPassword($data, $data->getPlainPassword());
            $data->setPassword($hashedPassword);
            $data->setPlainPassword(null);
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    /**
     * Only an administrator can grant an administrator role. The account of an existing administrator
     * is already protected by ApiPermissionVoter, before the request data are written to the entity.
     */
    private function isForbiddenPromotion(User $user, mixed $previousUser): bool
    {
        if (!$user->isAdmin() || ($previousUser instanceof User && $previousUser->isAdmin())) {
            return false;
        }

        $currentUser = $this->userHelper->getUser();

        // Users who edit their own account already carry the requested role here: they are not
        // administrators, or their previous role would have been an administrator role.
        return $user === $currentUser || !$currentUser->isAdmin();
    }
}
