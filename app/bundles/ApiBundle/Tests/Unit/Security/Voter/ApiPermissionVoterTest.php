<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Unit\Security\Voter;

use Mautic\ApiBundle\Security\Voter\ApiPermissionVoter;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class ApiPermissionVoterTest extends TestCase
{
    /**
     * Every case has the permission itself: only the administrator rule can refuse the access.
     */
    #[DataProvider('accountProvider')]
    public function testAdministratorAccountIsProtected(string $attribute, bool $targetIsAdmin, bool $currentUserIsAdmin, int $expected): void
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('isAdmin')->willReturn($currentUserIsAdmin);
        $security->method('hasEntityAccess')->willReturn(true);
        $security->method('isGranted')->willReturn(true);

        $role = new Role();
        $role->setIsAdmin($targetIsAdmin);
        $account = new User();
        $account->setRole($role);

        $token = new UsernamePasswordToken(new User(), 'main');

        $this->assertSame($expected, (new ApiPermissionVoter($security))->vote($token, $account, [$attribute]));
    }

    /**
     * @return iterable<string, array{string, bool, bool, int}>
     */
    public static function accountProvider(): iterable
    {
        yield 'a non-admin views an administrator' => ['user:users:viewown', true, false, VoterInterface::ACCESS_GRANTED];
        yield 'a non-admin replaces an administrator' => ['user:users:editown', true, false, VoterInterface::ACCESS_DENIED];
        yield 'a non-admin edits an administrator' => ['user:users:editother', true, false, VoterInterface::ACCESS_DENIED];
        yield 'a non-admin deletes an administrator' => ['user:users:deleteown', true, false, VoterInterface::ACCESS_DENIED];
        yield 'a non-admin edits another user' => ['user:users:editother', false, false, VoterInterface::ACCESS_GRANTED];
        yield 'an administrator edits an administrator' => ['user:users:editother', true, true, VoterInterface::ACCESS_GRANTED];
    }
}
