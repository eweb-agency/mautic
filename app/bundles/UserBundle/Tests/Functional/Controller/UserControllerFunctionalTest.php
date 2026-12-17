<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\Permission;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

class UserControllerFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams += [
            'saml_idp_own_private_key' => 'any_string',
        ];
        parent::setUp();
    }

    public function testEditGetPage(): void
    {
        $this->client->request('GET', '/s/users/edit/1');
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testRedirectNonExistingUser(): void
    {
        $crawler = $this->client->request('GET', '/s/users/edit/00000');
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('Users', $crawler->filter('h1')->text());
        $this->assertStringContainsString('User not found with', $crawler->filter('#flashes')->text());
    }

    public function testEditActionFormSubmissionValid(): void
    {
        $crawler                 = $this->client->request('GET', '/s/users/edit/1');
        $buttonCrawlerNode       = $crawler->selectButton('Save & Close');
        $form                    = $buttonCrawlerNode->form();
        $form['user[firstName]'] = 'test';
        $this->client->submit($form);

        $response = $this->client->getResponse();
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('has been updated!', $response->getContent());
    }

    public function testEditActionFormSubmissionInvalid(): void
    {
        $crawler = $this->client->request('GET', '/s/users/edit/1');

        $form = $crawler->selectButton('Save')->form([
            'user[firstName]'               => '',
            'user[lastName]'                => '',
            'user[email]'                   => 'invalid-email',
            'user[plainPassword][password]' => '',
        ]);

        $this->client->submit($form);

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString('The email entered is invalid.', $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, string> $data
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('dataNewUserForPasswordField')]
    public function testNewUserForPasswordField(array $data, string $message): void
    {
        $crawler = $this->client->request('GET', '/s/users/new');

        $formData = [
            'user[firstName]' => 'John',
            'user[lastName]'  => 'Doe',
            'user[email]'     => 'john.doe@example.com',
        ];

        $form = $crawler->selectButton('Save')->form($formData + $data);

        $this->client->submit($form);

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString($message, $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array<int, string|array<string, string>>>
     */
    public static function dataNewUserForPasswordField(): iterable
    {
        yield 'Blank' => [
            [
                'user[plainPassword][password]' => '',
                'user[plainPassword][confirm]'  => '',
            ],
            'Password cannot be blank.',
        ];

        yield 'Do not match with confirm' => [
            [
                'user[plainPassword][password]' => 'same',
            ],
            'Passwords do not match.',
        ];

        yield 'Minimum length' => [
            [
                'user[plainPassword][password]' => 'same',
                'user[plainPassword][confirm]'  => 'same',
            ],
            'Password must be at least 6 characters.',
        ];

        yield 'No stronger' => [
            [
                'user[plainPassword][password]' => 'same123',
                'user[plainPassword][confirm]'  => 'same123',
            ],
            'Please enter a stronger password. Your password must use a combination of upper and lower case, special characters and numbers.',
        ];
    }

    /**
     * @param array<string, string> $data
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('dataForEditUserForPasswordField')]
    public function testEditUserForPasswordField(array $data, string $message): void
    {
        $crawler = $this->client->request('GET', '/s/users/edit/1');

        $form = $crawler->selectButton('Save')->form($data);

        $this->client->submit($form);

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertStringContainsString($message, $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array<int, string|array<string, string>>>
     */
    public static function dataForEditUserForPasswordField(): iterable
    {
        yield 'Do not match with confirm' => [
            [
                'user[plainPassword][password]' => 'same',
            ],
            'Passwords do not match.',
        ];

        yield 'Minimum length' => [
            [
                'user[plainPassword][password]' => 'same',
                'user[plainPassword][confirm]'  => 'same',
            ],
            'Password must be at least 6 characters.',
        ];

        yield 'No stronger' => [
            [
                'user[plainPassword][password]' => 'same123',
                'user[plainPassword][confirm]'  => 'same123',
            ],
            'Please enter a stronger password. Your password must use a combination of upper and lower case, special characters and numbers.',
        ];
    }

    /**
     * @param array<mixed> $details
     */
    public function auditLogSetter(
        int $userId,
        string $userName,
        string $bundle,
        string $object,
        int $objectId,
        string $action,
        array $details,
    ): AuditLog {
        $auditLog = new AuditLog();
        $auditLog->setUserId($userId);
        $auditLog->setUserName($userName);
        $auditLog->setBundle($bundle);
        $auditLog->setObject($object);
        $auditLog->setObjectId($objectId);
        $auditLog->setAction($action);
        $auditLog->setDetails($details);
        $auditLog->setDateAdded(new \DateTime());
        $auditLog->setIpAddress('127.0.0.1');

        return $auditLog;
    }

    public function userSetter(Role $role): User
    {
        $user = new User();
        $user->setUsername('testuser');
        $user->setEmail('test@email.com');
        $user->setFirstName('Test');
        $user->setLastName('User');
        $user->setPassword('password');
        $user->setRole($role);
        $user->setLastLogin('2024-02-22 10:30:00');

        return $user;
    }

    public function testNonAdminCannotGrantAnAdminRole(): void
    {
        $adminRole = $this->getAdminRole();
        $user      = $this->loginUserManager();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/users/edit/'.$user->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('#user_role option[value="'.$adminRole->getId().'"]'));

        // A forged submission must not grant the role either.
        $form                   = $crawler->selectButton('Save')->form();
        $values                 = $form->getPhpValues();
        $values['user']['role'] = (string) $adminRole->getId();
        $this->client->request(Request::METHOD_POST, $form->getUri(), $values);

        $this->em->clear();
        $this->assertFalse($this->em->getRepository(User::class)->find($user->getId())->isAdmin());
    }

    public function testNonAdminCannotEditOrDeleteAnAdministrator(): void
    {
        $this->loginUserManager();

        $this->client->request(Request::METHOD_GET, '/s/users/edit/1');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request(Request::METHOD_POST, '/s/users/delete/1');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request(Request::METHOD_POST, '/s/users/batchDelete?ids='.urlencode('["1"]'));

        $this->em->clear();
        $this->assertNotNull($this->em->getRepository(User::class)->find(1));
    }

    public function testNonAdminStillEditsTheOtherUsers(): void
    {
        $user = $this->loginUserManager();

        $crawler                 = $this->client->request(Request::METHOD_GET, '/s/users/edit/'.$user->getId());
        $form                    = $crawler->selectButton('Save & Close')->form();
        $form['user[firstName]'] = 'Renamed';
        $this->client->submit($form);

        $this->em->clear();
        $this->assertSame('Renamed', $this->em->getRepository(User::class)->find($user->getId())->getFirstName());
    }

    public function testNonAdminCannotGrantAnAdminRoleWithTheApi(): void
    {
        $adminRole = $this->getAdminRole();
        $user      = $this->loginUserManager();
        $roleId    = $user->getRole()->getId();

        $this->patchUser($user->getId(), ['role' => '/api/v2/roles/'.$adminRole->getId(), 'plainPassword' => 'An0therPassw0rd!']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame($roleId, $this->getStoredRoleId($user->getId()));

        // The role itself must not change through the user either.
        $this->patchUser($user->getId(), ['role' => ['@id' => '/api/v2/roles/'.$roleId, 'isAdmin' => true], 'plainPassword' => 'An0therPassw0rd!']);
        $this->assertSame('0', (string) $this->connection->fetchOne('SELECT is_admin FROM '.MAUTIC_TABLE_PREFIX.'roles WHERE id = ?', [$roleId]));

        $this->client->request(Request::METHOD_PATCH, '/api/users/'.$user->getId().'/edit', ['role' => $adminRole->getId()]);
        $this->assertFalse($this->client->getResponse()->isSuccessful());
        $this->assertSame($roleId, $this->getStoredRoleId($user->getId()));
    }

    public function testNonAdminCannotChangeAnAdministratorWithTheApi(): void
    {
        $this->loginUserManager();
        $query    = 'SELECT username, email, password, role_id FROM '.MAUTIC_TABLE_PREFIX.'users WHERE id = 1';
        $expected = $this->connection->fetchAssociative($query);

        $this->patchUser(1, ['plainPassword' => 'An0therPassw0rd!']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request(Request::METHOD_DELETE, '/api/v2/users/1');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request(Request::METHOD_PATCH, '/api/users/1/edit', ['email' => 'forged@example.com']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request(Request::METHOD_DELETE, '/api/users/1/delete');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->assertSame($expected, $this->connection->fetchAssociative($query));
    }

    public function testAdministratorStillEditsAccountsWithTheApi(): void
    {
        $adminRole = $this->getAdminRole();
        $user      = $this->em->getRepository(User::class)->findOneBy(['username' => 'sales']);
        $this->assertNotNull($user);

        $this->patchUser(1, ['firstName' => 'Renamed', 'plainPassword' => 'An0therPassw0rd!']);
        $this->assertResponseIsSuccessful();

        $this->patchUser($user->getId(), ['role' => '/api/v2/roles/'.$adminRole->getId(), 'plainPassword' => 'An0therPassw0rd!']);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $this->assertSame('Renamed', $this->em->getRepository(User::class)->find(1)->getFirstName());
        $this->assertTrue($this->em->getRepository(User::class)->find($user->getId())->isAdmin());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function patchUser(int $id, array $payload): void
    {
        $this->client->request(
            Request::METHOD_PATCH,
            '/api/v2/users/'.$id,
            [],
            [],
            ['CONTENT_TYPE' => 'application/merge-patch+json'],
            json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    private function getStoredRoleId(int $userId): int
    {
        return (int) $this->connection->fetchOne('SELECT role_id FROM '.MAUTIC_TABLE_PREFIX.'users WHERE id = ?', [$userId]);
    }

    private function getAdminRole(): Role
    {
        $adminRole = $this->em->getRepository(Role::class)->findOneBy(['isAdmin' => true]);
        $this->assertNotNull($adminRole);

        return $adminRole;
    }

    /**
     * A non-admin user who may manage users (user:users full), logged in.
     */
    private function loginUserManager(): User
    {
        $role = new Role();
        $role->setName('User manager');
        $role->setIsAdmin(false);
        $this->em->persist($role);

        $permission = new Permission();
        $permission->setBundle('user');
        $permission->setName('users');
        $permission->setBitwise(1024);
        $role->addPermission($permission);
        $this->em->persist($permission);

        $user = new User();
        $user->setUsername('user-manager');
        $user->setEmail('user-manager@example.com');
        $user->setFirstName('First');
        $user->setLastName('Last');
        $user->setRole($role);
        /** @var PasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get('security.password_hasher_factory')->getPasswordHasher($user);
        $user->setPassword($hasher->hash('Maut1cR0cks!'));
        $this->em->persist($user);
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/s/logout');
        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', $user->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');

        return $user;
    }
}
