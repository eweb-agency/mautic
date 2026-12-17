<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Unit\ApiPlatform;

use ApiPlatform\Metadata\Patch;
use ApiPlatform\State\ProcessorInterface;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\UserBundle\ApiPlatform\UserProcessor;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserProcessorTest extends TestCase
{
    #[DataProvider('promotionProvider')]
    public function testPromotionIsReservedToAdministrators(bool $previousIsAdmin, bool $requestedIsAdmin, bool $currentUserIsAdmin, bool $isAllowed): void
    {
        $user        = $this->getUser($requestedIsAdmin);
        $currentUser = $this->getUser($currentUserIsAdmin);

        $this->assertSame($isAllowed, $this->isSaved($user, $this->getUser($previousIsAdmin), $currentUser));
    }

    /**
     * @return iterable<string, bool[]>
     */
    public static function promotionProvider(): iterable
    {
        yield 'a non-admin promotes another user' => [false, true, false, false];
        yield 'an administrator promotes another user' => [false, true, true, true];
        yield 'an administrator edits another administrator' => [true, true, true, true];
        yield 'an administrator demotes another administrator' => [true, false, true, true];
        yield 'a non-admin edits another user' => [false, false, false, true];
    }

    /**
     * The entity is also the current user: it already carries the requested role.
     */
    public function testUsersCannotPromoteThemselves(): void
    {
        $user = $this->getUser(true);

        $this->assertFalse($this->isSaved($user, $this->getUser(false), $user));
        $this->assertFalse($user->isAdmin(), 'The refused role must not stay on the entity.');
    }

    public function testAdministratorsEditThemselves(): void
    {
        $user = $this->getUser(true);

        $this->assertTrue($this->isSaved($user, $this->getUser(true), $user));
    }

    public function testNonAdminCannotCreateAnAdministrator(): void
    {
        $this->assertFalse($this->isSaved($this->getUser(true), null, $this->getUser(false)));
        $this->assertTrue($this->isSaved($this->getUser(true), null, $this->getUser(true)));
    }

    private function isSaved(User $user, ?User $previousUser, User $currentUser): bool
    {
        $userHelper = $this->createMock(UserHelper::class);
        $userHelper->method('getUser')->willReturn($currentUser);

        $isSaved          = false;
        $persistProcessor = $this->createMock(ProcessorInterface::class);
        $persistProcessor->method('process')->willReturnCallback(static function (User $data) use (&$isSaved): User {
            $isSaved = true;

            return $data;
        });

        $processor = new UserProcessor($persistProcessor, $this->createMock(UserPasswordHasherInterface::class), $userHelper);

        try {
            $processor->process($user, new Patch(), [], null === $previousUser ? [] : ['previous_data' => $previousUser]);
        } catch (AccessDeniedHttpException) {
            $this->assertFalse($isSaved);
        }

        return $isSaved;
    }

    private function getUser(bool $isAdmin): User
    {
        $role = new Role();
        $role->setIsAdmin($isAdmin);

        $user = new User();
        $user->setRole($role);

        return $user;
    }
}
